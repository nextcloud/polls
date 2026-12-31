<!--
  - SPDX-FileCopyrightText: 2016 Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Polls - an app, similar to doodle or DuD-Poll, for Nextcloud written in PHP and JS/Vue.
![psalm](https://github.com/nextcloud/polls/actions/workflows/static-analysis.yml/badge.svg)
![tests](https://github.com/nextcloud/polls/actions/workflows/phpunit.yml/badge.svg)
![puild](https://github.com/nextcloud/polls/actions/workflows/nodejs.yml/badge.svg)
![lint](https://github.com/nextcloud/polls/actions/workflows/lint.yml/badge.svg)

[![Dependabot status](https://img.shields.io/badge/Dependabot-enabled-brightgreen.svg?longCache=true&style=flat-square&logo=dependabot)](https://dependabot.com)
[![REUSE status](https://api.reuse.software/badge/github.com/nextcloud/polls)](https://api.reuse.software/info/github.com/nextcloud/polls)
[![Software License](https://img.shields.io/badge/license-AGPL-brightgreen.svg?style=flat-square)](COPYING)

[![Nextcloud32-33](https://img.shields.io/badge/Nextcloud%20Version-32--33-0082C9?logo=nextcloud)](https://nextcloud.com)
![GitHub Downloads (Releases)](https://img.shields.io/github/downloads/nextcloud/polls/total?label=Direct%20Downloads)
![GitHub Downloads (Appstore)](https://img.shields.io/github/downloads/nextcloud-releases/polls/total?label=Appstore%20Downloads)


# Free meeting schedule tool
- :next_track_button: Easy poll creation
- :hammer_and_wrench: Highly customizable
    - :envelope: Make your poll confidential by hiding the results until you want them to be discovered
    - :dark_sunglasses: Obfuscate participants' names from other participants or set strong anonymous mode
    - :timer_clock: Set an automatic expiry date
    - :heavy_plus_sign: Allow participants to add more options
    - :white_check_mark: Limit votes per option or user
    - ... :currency_exchange: and a lot more
- :mailbox_with_mail: Invite everyone you want
- :rocket: Export your poll to different spreadsheet formats or HTML
- :red_envelope: Let Polls automatically remind your invited users
- :speech_balloon: Comments
- :ballot_box_with_check: Confirm options after poll closing
- :loudspeaker: Subscribe to notifications per poll
- :date: Get hints about possible conflicting entries in your calendar around the date option
- :toolbox: Usable via REST-API ([documentation](docs/API.md))
- Supports the following nextcloud apps
    - Circles
    - Contacts
    - Activity

Find Polls in the [Nextcloud app store](https://apps.nextcloud.com/apps/polls).

## Commercial break and thank you
Thank you guys, who support this app over the years by reporting issues, ideas and even helping analyzing difficult situations. This app can only be maintained with your help and with your proven patience. This is the biggest value the app could get over the last years since I took over the maintenance of Polls.

Out of reasons, I am adding another way to support me directly by [spending me a :coffee:](https://buymeacoffee.com/dartcafe). But please, only do that if you can really afford it and have an advantage by using this app.

:notes: Commercial jingle fading off :musical_note:

For clarification: Polls is not maintained by Nextcloud, although it resides unter the Nextcloud organisation here on Github.

## Installation / Update
See [wiki](https://github.com/nextcloud/polls/wiki/Installation-help).

## Available occ commands
See [wiki](https://github.com/nextcloud/polls/wiki/occ).

## Support
- Report a bug or request a feature:  https://github.com/nextcloud/polls/issues
- Community support: https://help.nextcloud.com/c/apps/polls/

## Screenshots
Manage your polls and create new ones | Many configuration options | Share your poll with other people | Vote on mobile
:-:|:-:|:-:|:-:
![Manage Polls](screenshots/overview.png) | ![Vote](screenshots/edit-poll.png) | ![Edit poll](screenshots/share.png) | ![Share poll](screenshots/vote.png)

## Audit log
When the `admin_audit` app is enabled, Polls writes these entries to the audit log:

| Operation | Logged when |
|-----------|-------------|
| `polls.poll.archived` | A poll is archived by a user |
| `polls.poll.restored` | An archived poll is restored |
| `polls.poll.deleted` | A poll is deleted permanently, by a user or automatically |
| `polls.poll.owner_changed` | The ownership of a poll is transferred or taken over |
| `polls.share.created` | A poll is shared (including public links) or somebody is registered via a public link |
| `polls.share.deleted` | A poll share is deleted |
| `polls.share.restored` | A deleted poll share is restored |
| `polls.share.locked` | A poll share is locked |
| `polls.share.unlocked` | A locked poll share is unlocked |
| `polls.share.role_changed` | A share is promoted to poll admin or demoted to user |
| `polls.votes.deleted` | The votes of a participant are deleted by another user |
| `polls.app_settings.updated` | An administrator changes the app settings or a deleted group is removed from them |

Every entry names the actor: the user id of an account, `[share]` with the id of a public participant, `[console]` for `occ` commands, `[cron]` for background jobs or `[unknown]`. Background jobs started manually in the admin settings are attributed to the admin. Entries are written with the log level `info`, so logging has to be enabled for `admin_audit` (see `log.condition` in the Nextcloud documentation).

### Locked anonymous polls
In locked anonymous polls, anonymity deliberately takes precedence over the audit log. Actions of participants are not logged, because even an entry without a name would reveal the time of the action and could be used to identify the voter. These entries are missing for such polls:
- Access via a public link: neither the registration of guests nor the personal share created for users of this Nextcloud
- The deletion of the votes of a participant by another user

So the audit log does not show who entered a locked anonymous poll via a public link, or when. Actions of the poll owner and poll admins, like creating or locking shares, are still logged. Entries written before the poll was locked remain in the audit log.

### Background jobs
Polls deleted by background jobs are logged with the reason: the retention time of archived polls expired or the account of the owner was deleted. Other changes made by background jobs, like the automatic archiving of closed polls or the cleanup of shares after the deletion of a user or group, are not logged.

## Contribution Guidelines
Please read the [Code of Conduct](https://nextcloud.com/community/code-of-conduct/). This document offers some guidance to ensure Nextcloud participants can cooperate effectively in a positive and inspiring atmosphere, and to explain how together we can strengthen and support each other.

For more information please review the [guidelines for contributing](https://github.com/nextcloud/server/blob/master/.github/CONTRIBUTING.md) to this repository.

### Note: Prettier got removed from the project and all relies on eslint rules.
To avoid unwanted formattings from the build in prettier formatter in vscode add a local `.vscode/settings.json`:
```json
{
	"prettier.enable": false,
	"eslint.format.enable": true,
	"eslint.validate": ["javascript", "typescript", "vue"],
	"[javascript]": { "editor.defaultFormatter": "dbaeumer.vscode-eslint" },
	"[typescript]": { "editor.defaultFormatter": "dbaeumer.vscode-eslint" },
	"[vue]": { "editor.defaultFormatter": "dbaeumer.vscode-eslint" },
	"editor.codeActionsOnSave": {
		"source.fixAll.eslint": "explicit"
	}
}
```

This requires the [ESLint extension](https://marketplace.visualstudio.com/items?itemName=dbaeumer.vscode-eslint).
For other editors, configure ESLint as formatter or run `npm run lint:fix`.
