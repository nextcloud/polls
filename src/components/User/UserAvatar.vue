<!--
  - SPDX-FileCopyrightText: 2018 Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { User, VirtualUserItemType } from '../../Types/index.ts'

import { useIsDarkTheme } from '@nextcloud/vue/composables/useIsDarkTheme'
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import ContactGroupIcon from 'vue-material-design-icons/AccountGroupOutline.vue'
import GroupIcon from 'vue-material-design-icons/AccountMultipleOutline.vue'
import DeletedUserIcon from 'vue-material-design-icons/AccountOffOutline.vue'
import OpenPollIcon from 'vue-material-design-icons/Earth.vue'
import CircleIcon from 'vue-material-design-icons/GoogleCirclesExtended.vue'
import AnoymousIcon from 'vue-material-design-icons/Incognito.vue'
import LinkIcon from 'vue-material-design-icons/Link.vue'
import { useUserStatus } from '../../composables/useUserStatus.ts'

const {
	hideStatus = false,
	mdIconSize = 20,
	virtualUserType = undefined,
	user,
} = defineProps<Props>()

const route = useRoute()
const isDarkTheme = useIsDarkTheme()

interface Props {
	hideStatus?: boolean
	mdIconSize?: number
	virtualUserType?: VirtualUserItemType
	user: User
}
const computedIsGuest = computed(() => route.meta.publicVotePage || user.isNoUser !== false)

const avatarUserId = computed(() => {
	// The ids of users are hidden on public pages
	if (virtualUserType || computedIsGuest.value) {
		return user.displayName
	}
	return user.id
})

// NcAvatar would request the status for each avatar
const userStatus = useUserStatus(() => hideStatus || virtualUserType || user.isNoUser ? '' : user.id)

const iconTypeComponent = computed(() => {
	if (virtualUserType) {
		switch (virtualUserType) {
			case 'addPublicLink':
				return LinkIcon
			case 'internalAccess':
				return OpenPollIcon
			default:
				return null
		}
	} else {
		switch (user.type) {
			case 'public':
				return LinkIcon
			case 'anonymous':
				return AnoymousIcon
			case 'contactGroup':
				return ContactGroupIcon
			case 'group':
				return GroupIcon
			case 'circle':
				return CircleIcon
			case 'deleted':
				return DeletedUserIcon
			default:
				return null
		}
	}
})
</script>

<template>
	<!-- NcAvatar loads the image only once, the key replaces it after switching the theme -->
	<NcAvatar
		:key="String(isDarkTheme)"
		v-bind="$attrs"
		:isGuest="computedIsGuest"
		:isNoUser="user.isNoUser"
		:hideStatus="hideStatus"
		:preloadedUserStatus="userStatus"
		:displayName="user.displayName"
		:user="avatarUserId"
		class="user-item__avatar">
		<template v-if="iconTypeComponent" #icon>
			<component :is="iconTypeComponent" :size="mdIconSize" />
		</template>
	</NcAvatar>
</template>
