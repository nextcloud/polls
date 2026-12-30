/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { AxiosResponse } from '@nextcloud/axios'

import { ocsInstance } from './HttpApi.js'

export type UserStatus = {
	status: string | null
	message: string | null
	icon: string | null
}

const userStatus = {
	getStatus(userId: string): Promise<AxiosResponse<{ ocs: { data: UserStatus } }>> {
		return ocsInstance.request({
			method: 'GET',
			url: `user_status/api/v1/statuses/${encodeURIComponent(userId)}`,
			params: { format: 'json' },
		})
	},
}

export default userStatus
