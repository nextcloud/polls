/**
 * SPDX-FileCopyrightText: 2024 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { AxiosError } from '@nextcloud/axios'
import type { AppSettings, AppSettingsStore } from './appSettings.types'

import { showError, showSuccess } from '@nextcloud/dialogs/toast'
import { t } from '@nextcloud/l10n'
import cloneDeep from 'lodash/cloneDeep'
import debounce from 'lodash/debounce'
import isEqual from 'lodash/isEqual'
import omit from 'lodash/omit'
import omitBy from 'lodash/omitBy'
import pick from 'lodash/pick'
import pickBy from 'lodash/pickBy'
import { defineStore } from 'pinia'
import { AppSettingsAPI } from '../Api/index.ts'
import { Logger } from '../helpers/modules/logger.ts'

/**
 * Collect changes for this time in milliseconds, before they are written together
 */
const WRITE_DELAY = 1000

const defaultSettings: AppSettings = {
	allAccessGroups: [],
	allowCombo: true,
	allowPublicShares: true,
	allowAllAccess: true,
	allowPollCreation: true,
	allowPollDownload: true,
	autoArchive: false,
	autoDelete: false,
	autoArchiveOffset: 30,
	autoDeleteOffset: 30,
	defaultPrivacyUrl: '',
	defaultImprintUrl: '',
	disclaimer: '',
	imprintUrl: '',
	legalTermsInEmail: false,
	privacyUrl: '',
	showMailAddresses: false,
	showLogin: true,
	unrestrictedOwner: false,
	updateType: 'noPolling',
	useActivity: false,
	useCollaboration: true,
	useSiteLegalTerms: true,
	navigationPollsInList: true,
	finalPrivacyUrl: '',
	finalImprintUrl: '',
	comboGroups: [],
	publicSharesGroups: [],
	pollCreationGroups: [],
	pollDownloadGroups: [],
	showMailAddressesGroups: [],
	unrestrictedOwnerGroups: [],
}

/**
 * The settings as last received from the server, used to detect changed settings
 */
let savedSettings: AppSettings = cloneDeep(defaultSettings)

/**
 * Settings, which have been sent, but are not confirmed by the server yet,
 * i.e. because the request was cancelled by a newer one
 */
const unconfirmedSettings = new Set<keyof AppSettings>()

/**
 * Changed settings with their values at the time of the last call of write()
 */
let pendingSettings: Partial<AppSettings> = {}

/**
 * Number of the latest request, used to ignore outdated responses of load()
 */
let latestRequest = 0

const debouncedWrite = debounce((writeSettings: () => void) => writeSettings(), WRITE_DELAY)

/**
 * Get the names of all settings, which differ
 *
 * @param settings Current settings
 * @param reference Settings to compare with
 */
function getChangedKeys(settings: AppSettings, reference: AppSettings): (keyof AppSettings)[] {
	return (Object.keys(reference) as (keyof AppSettings)[])
		.filter((key) => !isEqual(settings[key], reference[key]))
}

export const useAppSettingsStore = defineStore('appSettings', {
	state: (): AppSettingsStore => ({
		...cloneDeep(defaultSettings),
		groups: [],
		status: {
			loadingGroups: false,
		},
	}),

	actions: {
		/**
		 * Take over the settings received from the server
		 * Settings, which were changed since the request was sent, are kept
		 *
		 * @param appSettings Settings from the response
		 * @param sentSettings Settings sent with the request
		 */
		setSavedSettings(appSettings: AppSettings, sentSettings: Partial<AppSettings> = {}): void {
			const newerChanges = getChangedKeys(this.$state, { ...savedSettings, ...sentSettings })
			savedSettings = cloneDeep(appSettings)
			unconfirmedSettings.clear()
			this.$patch(omit(appSettings, newerChanges))
		},

		/**
		 * Load the settings from the server
		 * The response is ignored, if a newer request was started in the meantime
		 */
		async load(): Promise<void> {
			latestRequest += 1
			const request = latestRequest
			try {
				const response = await AppSettingsAPI.getAppSettings()
				if (request === latestRequest) {
					this.setSavedSettings(response.data.appSettings)
				}
			} catch (error) {
				Logger.error('Error getting appSettings', { error })
			}
		},

		/**
		 * Write changed settings after a delay, so multiple changes result in one request
		 * Input, which is made during the delay, is not written until the next call
		 */
		write(): void {
			pendingSettings = cloneDeep(pick(this.$state, [
				...getChangedKeys(this.$state, savedSettings),
				...unconfirmedSettings,
			]))
			debouncedWrite(() => this.writeChanges())
		},

		/**
		 * Write pending changes without waiting for the delay
		 *
		 * @return true, if there are changes, which are not confirmed by the server yet
		 */
		flush(): boolean {
			debouncedWrite.flush()
			return unconfirmedSettings.size > 0 || getChangedKeys(this.$state, savedSettings).length > 0
		},

		/**
		 * Write pending settings, which differ from the saved ones or are not confirmed yet
		 */
		async writeChanges(): Promise<void> {
			const changedSettings: Partial<AppSettings> = pickBy(
				pendingSettings,
				(value, key) => unconfirmedSettings.has(key as keyof AppSettings)
					|| !isEqual(value, savedSettings[key as keyof AppSettings]),
			)
			pendingSettings = {}
			const changedKeys = Object.keys(changedSettings) as (keyof AppSettings)[]

			if (changedKeys.length === 0) {
				return
			}

			changedKeys.forEach((key) => unconfirmedSettings.add(key))
			latestRequest += 1

			try {
				const response = await AppSettingsAPI.writeAppSettings(changedSettings)
				this.setSavedSettings(response.data.appSettings, changedSettings)
				showSuccess(t('polls', 'Settings saved'))
			} catch (error) {
				if ((error as AxiosError)?.code === 'ERR_CANCELED') {
					return
				}
				Logger.error('Error writing appSettings', {
					error,
					appSettings: changedSettings,
				})
				showError(t('polls', 'Error saving settings'))

				if ((error as AxiosError)?.response?.status === 400) {
					this.resetSettings(changedSettings)
					await this.load()
				}
			}
		},

		/**
		 * Reset settings, which were rejected by the server, to the saved ones
		 * Settings, which were changed since the request was sent, are kept
		 *
		 * @param rejectedSettings Settings sent with the request
		 */
		resetSettings(rejectedSettings: Partial<AppSettings>): void {
			const isRejected = (value: unknown, key: string) => key in rejectedSettings
				&& isEqual(value, rejectedSettings[key as keyof AppSettings])

			pendingSettings = omitBy(pendingSettings, isRejected)
			unconfirmedSettings.clear()
			this.$patch(cloneDeep(pick(savedSettings, Object.keys(pickBy(this.$state, isRejected)))))
		},

		loadGroups(query: string): void {
			const debouncedLoad = this.$debounce(async () => {
				this.status.loadingGroups = true

				try {
					const response = await AppSettingsAPI.getGroups(query)
					this.groups = response.data.groups
					this.status.loadingGroups = false
				} catch (error) {
					if ((error as AxiosError)?.code === 'ERR_CANCELED') {
						return
					}
					Logger.error('Error getting groups', { error })
					this.status.loadingGroups = false
				}
			}, 500)

			debouncedLoad()
		},
	},
})
