<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Controller;

use OCA\Polls\AppInfo\Application;
use OCA\Polls\Attributes\ShareTokenRequired;
use OCA\Polls\Db\Poll;
use OCA\Polls\Exceptions\Exception;
use OCA\Polls\Exceptions\InsufficientAttributesException;
use OCA\Polls\Helper\AssetLoader;
use OCA\Polls\Helper\Teaser;
use OCA\Polls\Model\Sequence;
use OCA\Polls\Model\Settings\AppSettings;
use OCA\Polls\Model\SimpleOption;
use OCA\Polls\Service\CommentService;
use OCA\Polls\Service\MailService;
use OCA\Polls\Service\OptionService;
use OCA\Polls\Service\PollService;
use OCA\Polls\Service\ShareService;
use OCA\Polls\Service\SubscriptionService;
use OCA\Polls\Service\SystemService;
use OCA\Polls\Service\VoteService;
use OCA\Polls\Service\WatchService;
use OCA\Polls\UserSession;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Template\PublicTemplateResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Defaults;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Util;

/**
 * Always use parent's class response* methods to make sure, the token gets set correctly.
 * Requesting the token inside the controller is not possible, because the token is submitted
 * as a paramter and not known while contruction time
 * @psalm-api
 * @psalm-import-type SimpleOptionsArray from SimpleOption
 * @psalm-import-type SequenceArray from Sequence
 */
class PublicController extends BaseController {
	public function __construct(
		string $appName,
		IRequest $request,
		private IAppConfig $appConfig,
		private UserSession $userSession,
		private AppSettings $appSettings,
		private CommentService $commentService,
		private Defaults $defaults,
		private OptionService $optionService,
		private PollService $pollService,
		private ShareService $shareService,
		private SubscriptionService $subscriptionService,
		private SystemService $systemService,
		private IURLGenerator $urlGenerator,
		private VoteService $voteService,
		private WatchService $watchService,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * @return TemplateResponse|PublicTemplateResponse
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'GET', url: '/s/{token}', postfix: 'public')]
	#[FrontpageRoute(verb: 'GET', url: '/s/{token}/register', postfix: 'register')]
	public function votePage() {
		Util::addScript(Application::APP_ID, AssetLoader::getScript('main'));
		$poll = $this->getAccessiblePoll();
		$params = ['pageTitle' => $poll?->getTitle() ?? ''];

		if ($this->userSession->getIsLoggedIn()) {
			return new TemplateResponse(Application::APP_ID, 'main', $params);
		} else {
			if ($poll) {
				$this->addLinkPreview($poll);
			}
			$template = new PublicTemplateResponse(Application::APP_ID, 'main', $params);
			$template->setFooterVisible($this->appConfig->getValueBool('polls', AppSettings::SETTING_USE_SITE_LEGAL, true));
			return $template;
		}
	}

	/**
	 * The poll of the share or null, if it is not accessible
	 */
	private function getAccessiblePoll(): ?Poll {
		try {
			return $this->pollService->get($this->userSession->getShare()->getPollIdOrFail());
		} catch (Exception $e) {
			// The page has to be delivered anyway, the frontend handles the missing access
			return null;
		}
	}

	/**
	 * Add Open Graph tags, which are used by messengers and social networks to show a preview of the link.
	 * They do not execute JavaScript, so the tags have to be part of the delivered page.
	 */
	private function addLinkPreview(Poll $poll): void {
		$siteName = $this->defaults->getName();
		$description = Teaser::fromMarkdown($poll->getDescription());

		if ($description === '') {
			$slogan = $this->defaults->getSlogan();
			$description = $slogan === '' ? $siteName : $siteName . ' - ' . $slogan;
		}

		$tags = [
			'og:title' => $poll->getTitle(),
			'og:description' => $description,
			'og:site_name' => $siteName,
			'og:url' => $this->urlGenerator->linkToRouteAbsolute(
				Application::APP_ID . '.public.votePagepublic',
				['token' => $this->userSession->getShareToken()]
			),
			'og:type' => 'website',
			'og:image' => $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'favicon-fb.png')),
		];

		foreach ($tags as $property => $content) {
			Util::addHeader('meta', ['property' => $property, 'content' => $content]);
		}
	}

	/**
	 * get complete poll via token
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'GET', url: '/s/{token}/poll')]
	public function getPoll(): JSONResponse {
		return $this->response(function () {
			return [
				'poll' => $this->pollService->get($this->userSession->getShare()->getPollIdOrFail()),
			];
		});
	}

	/**
	 * get session information
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'GET', url: '/s/{token}/session')]
	public function getSession(): JSONResponse {
		return $this->response(function () {
			$share = $this->shareService->getEffectiveShare();
			return [
				'token' => $share->getToken(),
				'currentUser' => $this->userSession->getCurrentUser(),
				'share' => $share,
				'appPermissions' => $this->appSettings->getPermissionsArray(),
				'appSettings' => $this->appSettings->getAppSettings(),
			];
		});
	}

	/**
	 * Watch poll for updates
	 * @param string $mode the mode of watching, e.g. 'longPolling'
	 * @param int|null $offset only watch changes after this timestamp
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'GET', url: '/s/{token}/watch')]
	public function watchPoll(string $mode, ?int $offset): JSONResponse {
		return $this->response(fn () => [
			'updates' => $this->watchService->watchUpdates($this->userSession->getShare()->getPollIdOrFail(), $mode, $offset)
		]);
	}

	/**
	 * Get share
	 * @param string $token Share token
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'GET', url: '/s/{token}/share')]
	public function getShare(string $token): JSONResponse {
		return $this->response(fn () => [
			'share' => $this->shareService->getEffectiveShare($token)
		]);
	}

	/**
	 * Get votes
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'GET', url: '/s/{token}/votes')]
	public function getVotes(): JSONResponse {
		return $this->response(fn () => $this->voteService->listWithVoters($this->userSession->getShare()->getPollIdOrFail()));
	}

	/**
	 * Delete current user's votes
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'DELETE', url: '/s/{token}/user')]
	public function deleteUser(): JSONResponse {
		$pollId = $this->userSession->getShare()->getPollIdOrFail();
		$this->voteService->deleteUserFromPoll($pollId);
		return $this->response(fn () => [
			'poll' => $this->pollService->get($pollId),
			'options' => $this->optionService->list($pollId),
			...$this->voteService->listWithVoters($pollId),
		]);
	}

	/**
	 * Delete current user's orphaned votes
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'DELETE', url: '/s/{token}/votes/orphaned')]
	public function deleteOrphanedVotes(): JSONResponse {
		$pollId = $this->userSession->getShare()->getPollIdOrFail();
		$this->voteService->deleteUserFromPoll($pollId, deleteOnlyOrphaned: true);
		return $this->response(fn () => [
			'poll' => $this->pollService->get($pollId),
			'options' => $this->optionService->list($pollId),
			...$this->voteService->listWithVoters($pollId),
		]);
	}

	/**
	 * Get options
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'GET', url: '/s/{token}/options')]
	public function getOptions(): JSONResponse {
		return $this->response(fn () => [
			'options' => $this->optionService->list($this->userSession->getShare()->getPollIdOrFail())
		]);
	}

	/**
	 * Add options
	 * @param SimpleOptionsArray $option Options text for text poll
	 * @param SequenceArray $sequence Sequence of the option
	 * @param bool $voteYes Vote yes
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'POST', url: '/s/{token}/option')]
	public function addOption(
		array $option,
		bool $voteYes = false,
		?array $sequence = null,
	): JSONResponse {
		$pollId = $this->userSession->getShare()->getPollId();

		/** @psalm-suppress RiskyTruthyFalsyComparison */
		if (!$pollId) {
			throw new InsufficientAttributesException('PollId of share is missing or invalid');
		}

		return $this->response(fn () => array_merge(
			$this->optionService->addWithSequenceAndAutoVote(
				$pollId,
				SimpleOption::fromArray($option),
				$voteYes,
				Sequence::fromArray($sequence),
			),
			['options' => $this->optionService->list($pollId)],
			$this->voteService->listWithVoters($pollId),
		), Http::STATUS_CREATED);
	}

	/**
	 * Delete option
	 * @param int $optionId Option Id to delete
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'DELETE', url: '/s/{token}/option/{optionId}')]
	public function deleteOption(int $optionId): JSONResponse {
		return $this->response(fn () => [
			'option' => $this->optionService->delete($optionId)
		]);
	}

	/**
	 * Restore option
	 * @param int $optionId Option Id to restore
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'POST', url: '/s/{token}/option/{optionId}/restore')]
	public function restoreOption(int $optionId): JSONResponse {
		return $this->response(fn () => [
			'option' => $this->optionService->delete($optionId, true)
		]);
	}

	/**
	 * Set Vote
	 * @param int $optionId poll id
	 * @param string $setTo Answer string
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'PUT', url: '/s/{token}/vote')]
	public function setVote(int $optionId, string $setTo): JSONResponse {
		$option = $this->optionService->get($optionId);
		// The vote has to be set first, the other entries depend on it
		return $this->response(fn () => [
			'vote' => $this->voteService->set($optionId, $setTo),
			'poll' => $this->pollService->get($option->getPollId()),
			'options' => $this->optionService->list($option->getPollId()),
			...$this->voteService->listWithVoters($option->getPollId()),
		]);
	}

	/**
	 * Get Comments
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'GET', url: '/s/{token}/comments')]
	public function getComments(): JSONResponse {
		return $this->response(fn () => [
			'comments' => $this->commentService->list($this->userSession->getShare()->getPollIdOrFail())
		]);
	}

	/**
	 * Write a new comment to the db and returns the new comment as array
	 * @param string $message Comment text to add
	 * @param bool $confidential Whether the comment is only visible to the poll owner and the author
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'POST', url: '/s/{token}/comment')]
	public function addComment(string $message, bool $confidential = false): JSONResponse {
		return $this->response(fn () => [
			'comment' => $this->commentService->add($message, $this->userSession->getShare()->getPollIdOrFail(), $confidential)
		]);
	}

	/**
	 * Delete Comment
	 * @param int $commentId Id of comment to delete
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'DELETE', url: '/s/{token}/comment/{commentId}')]
	public function deleteComment(int $commentId): JSONResponse {
		return $this->response(fn () => [
			'comment' => $this->commentService->delete($commentId)
		]);
	}

	/**
	 * Restore deleted Comment
	 * @param int $commentId Id of comment to restore
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'PUT', url: '/s/{token}/comment/{commentId}/restore')]
	public function restoreComment(int $commentId): JSONResponse {
		return $this->response(fn () => [
			'comment' => $this->commentService->delete($commentId, true)
		]);
	}

	/**
	 * Get subscription status
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'GET', url: '/s/{token}/subscription')]
	public function getSubscription(): JSONResponse {
		return $this->response(fn () => [
			'subscribed' => $this->subscriptionService->get($this->userSession->getShare()->getPollIdOrFail())
		]);
	}

	/**
	 * subscribe
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'PUT', url: '/s/{token}/subscribe')]
	public function subscribe(): JSONResponse {
		return $this->response(fn () => [
			'subscribed' => $this->subscriptionService->set(true, $this->userSession->getShare()->getPollIdOrFail())
		]);
	}

	/**
	 * Unsubscribe
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'PUT', url: '/s/{token}/unsubscribe')]
	public function unsubscribe(): JSONResponse {
		return $this->response(fn () => [
			'subscribed' => $this->subscriptionService->set(false, $this->userSession->getShare()->getPollIdOrFail())
		]);
	}

	/**
	 * Validate it the user name is reserved
	 * return false, if this username already exists as a user or as a participant of the poll
	 * @param string $displayName Name string to check for validation
	 * @param string $token Share token
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[AnonRateLimit(limit: Application::PUBLIC_RATE_LIMIT, period: Application::PUBLIC_RATE_LIMIT_PERIOD)]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'POST', url: '/check/username')]
	public function validatePublicDisplayName(string $displayName, string $token): JSONResponse {
		return $this->response(fn () => [
			'name' => $this->systemService->validatePublicUsernameByToken($displayName, $token)
		]);
	}

	/**
	 * Roll the dice to generate a random username
	 * @param string $token Share token
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'POST', url: '/randomname')]
	public function getRandomUserName(string $token): JSONResponse {
		return $this->response(fn () => [
			'name' => $this->systemService->getRandomDisplayName($token)
		]);
	}

	/**
	 * Validate email address (simple validation)
	 * @param string $emailAddress Email address string to check for validation
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'GET', url: '/check/emailaddress/{emailAddress}')]
	public function validateEmailAddress(string $emailAddress): JSONResponse {
		return $this->response(fn () => [
			'result' => MailService::validateEmailAddress($emailAddress), 'emailAddress' => $emailAddress
		]);
	}

	/**
	 * Change displayName
	 * @param string $displayName New name
	 * @param string $token Share token
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[AnonRateLimit(limit: Application::PUBLIC_RATE_LIMIT, period: Application::PUBLIC_RATE_LIMIT_PERIOD)]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'PUT', url: '/s/{token}/name/{displayName}')]
	public function setDisplayName(string $token, string $displayName): JSONResponse {
		return $this->response(fn () => [
			'share' => $this->shareService->setDisplayname($displayName, $token)
		]);
	}

	/**
	 * Set EmailAddress
	 * @param string $token Share token
	 * @param string $emailAddress New email address
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'PUT', url: '/s/{token}/email/{emailAddress}')]
	public function setEmailAddress(string $token, string $emailAddress = ''): JSONResponse {
		return $this->response(fn () => [
			'share' => $this->shareService->setEmailAddress($this->shareService->getEffectiveShare($token), $emailAddress)
		]);
	}

	/**
	 * Set EmailAddress
	 * @param string $token Share token
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'DELETE', url: '/s/{token}/email')]
	public function deleteEmailAddress(string $token): JSONResponse {
		return $this->response(fn () => [
			'share' => $this->shareService->deleteEmailAddress($this->shareService->getEffectiveShare($token))
		]);
	}

	/**
	 * Create a personal share from a public share
	 * or update an email share with the username
	 * @param string $token Share token
	 * @param string $displayName Name
	 * @param string $emailAddress Email address
	 * @param string $timeZone timezone string
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[AnonRateLimit(limit: Application::PUBLIC_RATE_LIMIT, period: Application::PUBLIC_RATE_LIMIT_PERIOD)]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'POST', url: '/s/{token}/register')]
	public function register(string $token, string $displayName, string $emailAddress = '', string $timeZone = ''): JSONResponse {
		return $this->response(fn () => [
			'share' => $this->shareService->registerGuest($token, $displayName, $emailAddress, $timeZone),
		], Http::STATUS_CREATED);
	}

	/**
	 * Send the personal link to an external participant
	 * @param string $token Share token
	 * @param string $emailAddress Send the link to this address instead of the stored one
	 */
	#[PublicPage]
	#[ShareTokenRequired]
	#[AnonRateLimit(limit: Application::PUBLIC_RATE_LIMIT, period: Application::PUBLIC_RATE_LIMIT_PERIOD)]
	#[OpenAPI(OpenAPI::SCOPE_IGNORE)]
	#[FrontpageRoute(verb: 'POST', url: '/s/{token}/resend')]
	public function sendPersonalLink(string $token, string $emailAddress = ''): JSONResponse {
		return $this->response(function () use ($token, $emailAddress): array {
			$share = $this->shareService->getEffectiveShare($token);
			return [
				'sentResult' => $this->shareService->sendPersonalLink($share, $emailAddress),
				'share' => $share,
			];
		});
	}
}
