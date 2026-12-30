/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { UserStatus } from '../Api/modules/userStatus.ts'

import { getCurrentUser } from '@nextcloud/auth'
import { subscribe } from '@nextcloud/event-bus'
import { loadState } from '@nextcloud/initial-state'
import { readonly, ref, watch } from 'vue'
import { UserStatusAPI } from '../Api/index.ts'

declare module '@nextcloud/event-bus' {
	interface NextcloudEvents {
		'user_status:status.updated': UserStatus & { userId: string }
	}
}

type CacheEntry = {
	expires: number
	status: Promise<UserStatus>
}

const CACHE_TIME = 5 * 60 * 1000
const NO_STATUS: UserStatus = { status: null, message: null, icon: null }

const cache = new Map<string, CacheEntry>()

function setCache(userId: string, status: Promise<UserStatus>) {
	cache.set(userId, { expires: Date.now() + CACHE_TIME, status })
}

// The current user changed the status
subscribe('user_status:status.updated', ({ userId, status, message, icon }) => {
	setCache(userId, Promise.resolve({ status, message, icon }))
})

function isAvailable(): boolean {
	const capabilities = loadState<{ user_status?: { enabled: boolean } }>('core', 'capabilities', {})
	return !!capabilities.user_status?.enabled && !!getCurrentUser()
}

async function fetchStatus(userId: string): Promise<UserStatus> {
	try {
		const response = await UserStatusAPI.getStatus(userId)
		return response.data.ocs.data
	} catch {
		// Users without a status are reported as not found
		return NO_STATUS
	}
}

function getStatus(userId: string): Promise<UserStatus> {
	const cached = cache.get(userId)
	if (cached && cached.expires > Date.now()) {
		return cached.status
	}

	const status = fetchStatus(userId)
	setCache(userId, status)
	return status
}

/**
 * Status of a user. It is requested only once, no matter how often the user is displayed
 *
 * @param getUserId returns the id of the user or an empty string, if no status is needed
 */
export function useUserStatus(getUserId: () => string) {
	const userStatus = ref<UserStatus>(NO_STATUS)

	watch(getUserId, async (userId) => {
		userStatus.value = NO_STATUS
		if (!userId || !isAvailable()) {
			return
		}
		const status = await getStatus(userId)
		// The user could have changed meanwhile
		if (userId === getUserId()) {
			userStatus.value = status
		}
	}, { immediate: true })

	return readonly(userStatus)
}
