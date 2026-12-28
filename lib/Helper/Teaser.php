<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Polls\Helper;

use League\CommonMark\GithubFlavoredMarkdownConverter;

class Teaser {
	public const MAX_LENGTH = 200;

	/**
	 * Convert markdown to a single line of plain text and shorten it at the end of a word
	 *
	 * The result is not escaped.
	 */
	public static function fromMarkdown(string $markdown, int $maxLength = self::MAX_LENGTH): string {
		$converter = new GithubFlavoredMarkdownConverter([
			'html_input' => 'strip',
			'allow_unsafe_links' => false,
		]);
		$html = $converter->convert($markdown)->getContent();
		$text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = trim((string)preg_replace('/\s+/u', ' ', $text));

		if (mb_strlen($text) <= $maxLength) {
			return $text;
		}

		// One character is reserved for the ellipsis, the last word is dropped, because it may be incomplete
		$text = mb_substr($text, 0, $maxLength - 1);
		return preg_replace('/\s+\S*$/u', '', $text) . '…';
	}
}
