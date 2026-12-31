<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Polls API

| Version | Status                                              |
| ------- | --------------------------------------------------- |
| `v2`    | Current version                                     |
| `v1.0`  | Deprecated since Polls 9.4, will be removed in 2027 |

Optional additions to the endpoints or its payload may occur.

The Polls API is documented via the [OpenAPI](https://www.openapis.org/) specification.
The generated spec files are located in the root of this repository:

| File                          | Scope                                               |
| ----------------------------- | --------------------------------------------------- |
| `openapi.json`                | Endpoints of `v2` available to regular users        |
| `openapi-administration.json` | Admin-only endpoints of `v2`                        |
| `openapi-deprecated.json`     | All endpoints of `v1.0`                             |
| `openapi-full.json`           | All endpoints of both versions                      |

## Browsing the spec

The app [OCS API Viewer](https://apps.nextcloud.com/apps/ocs_api_viewer) shows the files inside of Nextcloud.

Use any OpenAPI-compatible viewer, e.g. [Swagger UI](https://swagger.io/tools/swagger-ui/)
or the [Redoc CLI](https://github.com/Redocly/redoc):

```bash
npx @redocly/cli preview-docs openapi.json
```

[Bruno](https://www.usebruno.com/) can import the spec directly:
_File → Import Collection → OpenAPI V3 → select `openapi.json`_

## Base URL

All endpoints are served under:

```
/ocs/v2.php/apps/polls
```

## Authentication

Standard Nextcloud authentication applies (Basic Auth, App Passwords, session cookies).

```bash
curl -u username:password https://nextcloud.example.com/ocs/v2.php/apps/polls/api/v2/polls
```

## Available enum values

Valid values for poll type, access mode, showResults, and votingVariant are exposed
through the [Nextcloud Capabilities API](https://docs.nextcloud.com/server/latest/developer_manual/client_apis/OCS/ocs-api-overview.html#capabilities):

```
GET /ocs/v2.php/cloud/capabilities
```

Look for the `polls` key in the response.

The supported versions of the API are listed as `apiVersions`. The key is missing, if only `v1.0` is supported.

## Status codes

| Status | Meaning                                                       |
| ------ | ------------------------------------------------------------- |
| `304`  | No updates while watching a poll                              |
| `400`  | Invalid input                                                 |
| `401`  | Not logged in                                                 |
| `403`  | Not allowed for the current user                              |
| `404`  | Not found                                                     |
| `409`  | The limit of votes is reached or the mode of watching changed |
| `429`  | Too many requests, e.g. with unknown share tokens             |

## Migrating from v1.0 to v2

Replace `/api/v1.0/` by `/api/v2/` and check these differences:

- Errors are answered with the [status codes](#status-codes) above. `v1.0` answers nearly all of them with `400`.
- Listing comments or shares and subscribing to a poll without permission is answered with `403`.
  `v1.0` answers with an empty list or `"subscribed": false`.
- Adding a comment (`POST /poll/{pollId}/comment`) is answered with `201` instead of `200`.
- Restoring a comment is `PUT /comment/{commentId}/restore` instead of `POST`, like all other restore endpoints.
- The email address of a participant is set by `PUT /s/{token}/email` with `emailAddress` in the body
  instead of the URL, to keep it out of the log files of the server.
- Updating an option (`PUT /option/{optionId}`): The parameter is called `isoTimestamp` instead of `isoTimestamo`.
- Lists of votes contain every participant only once, because repeating them for every vote results in huge responses.
  The participants are listed in `voters`, and `voter` of a vote is the position in this list (starting with 0).
  This replaces `user` in the lists of `GET /poll/{pollId}`, `GET /poll/{pollId}/votes` and `POST /poll/{pollId}/option`.
- Adding an option (`POST /poll/{pollId}/option`): `repetitions` was removed from the response,
  because it contained the same as `options`.

## Keeping the spec up to date

The spec is generated from source annotations and must be regenerated after any
endpoint change:

```bash
composer run openapi
```

A CI check enforces that the committed spec matches the current source.
