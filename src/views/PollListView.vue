<!--
  - SPDX-FileCopyrightText: 2018 Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { FilterType } from '../stores/polls.types'

import { showError } from '@nextcloud/dialogs/toast'
import { n, t } from '@nextcloud/l10n'
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import ActionAddPoll from '../components/Actions/modules/ActionAddPoll.vue'
import ActionToggleSidebar from '../components/Actions/modules/ActionToggleSidebar.vue'
import PollsAppIcon from '../components/AppIcons/PollsAppIcon.vue'
import HeaderBar from '../components/Base/modules/HeaderBar.vue'
import IntersectionObserver from '../components/Base/modules/IntersectionObserver.vue'
import LoadingOverlay from '../components/Base/modules/LoadingOverlay.vue'
import PollItem from '../components/PollList/PollItem.vue'
import PollItemActions from '../components/PollList/PollItemActions.vue'
import PollListSort from '../components/PollList/PollListSort.vue'
import { usePollGroupsStore } from '../stores/pollGroups.ts'
import { pollCategories } from '../stores/polls.constants'
import { usePollsStore } from '../stores/polls.ts'
import { usePreferencesStore } from '../stores/preferences.ts'
import { useSessionStore } from '../stores/session.ts'

const pollsStore = usePollsStore()
const pollGroupsStore = usePollGroupsStore()
const preferencesStore = usePreferencesStore()
const sessionStore = useSessionStore()
const router = useRouter()
const route = useRoute()

const title = computed(() => {
	if (route.meta.groupPage) {
		return (
			pollGroupsStore.currentPollGroup?.titleExt
			|| pollGroupsStore.currentPollGroup?.name
			|| ''
		)
	}
	return pollCategories[route.params.type as FilterType].title
})

const showMore = computed(() => pollsStore.chunkedList.length < pollsStore.pollsFilteredSorted.length
	&& pollsStore.meta.status !== 'loading')

const countLoadedPolls = computed(() => Math.min(pollsStore.chunkedList.length, pollsStore.pollsFilteredSorted.length))

const infoLoaded = computed(() => n(
	'polls',
	'{loadedPolls} of {countPolls} poll loaded.',
	'{loadedPolls} of {countPolls} polls loaded.',
	pollsStore.pollsFilteredSorted.length,
	{
		loadedPolls: countLoadedPolls.value,
		countPolls: pollsStore.pollsFilteredSorted.length,
	},
))

const description = computed(() => {
	if (route.meta.groupPage) {
		return pollGroupsStore.currentPollGroup?.description || ''
	}

	return pollCategories[route.params.type as FilterType].description
})

const emptyPollListnoPolls = computed(() => pollsStore.pollsFilteredSorted.length < 1)

const loadingOverlayProps = {
	name: t('polls', 'Loading overview…'),
	teleportTo: '#content-vue',
	loadingTexts: [
		t('polls', 'Fetching polls…'),
		t('polls', 'Checking access…'),
		t('polls', 'Almost ready…'),
		t('polls', 'Do not go away…'),
		t('polls', 'Please be patient…'),
	],
}

const emptyContentProps = computed(() => ({
	name: t('polls', 'No polls found for this category'),
	description: t('polls', 'Add one or change category!'),
}))

/**
 *
 * @param pollId - The poll id to clone
 */
function gotoPoll(pollId: number) {
	router.push({
		name: 'vote',
		params: { id: pollId },
	})
}

/**
 *
 */
async function loadMore() {
	try {
		pollsStore.addChunk()
	} catch {
		showError(t('polls', 'Error loading more polls'))
	}
}
</script>

<template>
	<NcAppContent class="poll-list">
		<HeaderBar>
			<template #title>
				{{ title }}
			</template>
			{{ description }}
			<template #right>
				<ActionAddPoll v-if="preferencesStore.user.useNewPollInPollist" />
				<PollListSort />
				<ActionToggleSidebar
					v-if="
						pollGroupsStore.currentPollGroup?.owner.id
							=== sessionStore.currentUser.id
					" />
			</template>
		</HeaderBar>

		<div class="area__main">
			<TransitionGroup
				v-if="!emptyPollListnoPolls"
				tag="div"
				name="list"
				class="poll-list__list">
				<PollItem
					v-for="poll in pollsStore.chunkedList"
					:key="poll.id"
					:poll="poll"
					@gotoPoll="gotoPoll(poll.id)">
					<template #actions>
						<PollItemActions
							v-if="
								poll.permissions.edit
									|| (poll.permissions.view && sessionStore.appPermissions.pollCreation)
									|| (route.params.type === 'admin' && sessionStore.currentUser.isAdmin)
							"
							:key="`actions-${poll.id}`"
							:poll="poll" />
					</template>
				</PollItem>
			</TransitionGroup>

			<IntersectionObserver
				v-if="showMore"
				key="observer"
				class="observer_section"
				@visible="loadMore">
				<div class="clickable_load_more" @click="loadMore">
					{{ infoLoaded }}
					{{ t('polls', 'Click here to load more') }}
				</div>
			</IntersectionObserver>

			<NcEmptyContent v-if="emptyPollListnoPolls" v-bind="emptyContentProps">
				<template #icon>
					<PollsAppIcon />
				</template>
			</NcEmptyContent>
		</div>
		<LoadingOverlay
			:show="pollsStore.meta.status === 'loading'"
			v-bind="loadingOverlayProps" />
	</NcAppContent>
</template>

<style lang="scss">
.poll-list__list {
	display: grid;
	grid-auto-rows: 1fr;
	margin: 0 0.5rem 1rem;
	grid-template-columns: auto minmax(13.3rem, 1fr) auto auto;
}

.observer_section {
	display: flex;
	justify-content: center;
	align-items: center;
	padding: 1rem 0;
}

.clickable_load_more {
	cursor: pointer;
	font-weight: bold;
}
</style>
