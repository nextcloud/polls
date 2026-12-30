<!--
  - SPDX-FileCopyrightText: 2025 Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { ButtonVariant } from '@nextcloud/vue/components/NcButton'
import type { Poll } from '../../stores/poll.types'

import { showError, showInfo } from '@nextcloud/dialogs/toast'
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionInput from '@nextcloud/vue/components/NcActionInput'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import TransferPollIcon from 'vue-material-design-icons/AccountSwitchOutline.vue'
import ArchivePollIcon from 'vue-material-design-icons/ArchiveOutline.vue'
import IconArrowLeft from 'vue-material-design-icons/ArrowLeft.vue'
import ClonePollIcon from 'vue-material-design-icons/ContentCopy.vue'
import MinusIcon from 'vue-material-design-icons/Minus.vue'
import PlusIcon from 'vue-material-design-icons/Plus.vue'
import RestorePollIcon from 'vue-material-design-icons/RecycleVariant.vue'
import DeletePollIcon from 'vue-material-design-icons/TrashCanOutline.vue'
import DeletePollDialog from '../Modals/DeletePollDialog.vue'
import TransferPollDialog from '../Modals/TransferPollDialog.vue'
import { usePollGroupsStore } from '../../stores/pollGroups.ts'
import { usePollsStore } from '../../stores/polls.ts'
import { useSessionStore } from '../../stores/session.ts'

const { poll } = defineProps<{ poll: Poll }>()

const router = useRouter()
const route = useRoute()

const pollsStore = usePollsStore()
const pollGroupsStore = usePollGroupsStore()
const sessionStore = useSessionStore()

// Administrative actions are only offered in the administration list,
// independent of the access to the poll
const adminAccess = computed(() => route.params.type === 'admin' && sessionStore.currentUser.isAdmin)

const showDeleteDialog = ref(false)
const showTransferDialog = ref(false)
const subMenu = ref<'addToGroup' | 'removeFromGroup' | null>(null)

const newGroupTitle = ref('')

const showTakeOverDialog = ref(false)
const takeOverDialog = {
	name: t('polls', 'Take over poll?'),
	message: t(
		'polls',
		'You will become the new owner and {username} will get notified.',
		{ username: poll.owner.displayName },
	),

	buttons: [
		{ label: t('polls', 'Cancel') },
		{
			label: t('polls', 'Ok'),
			variant: 'primary' as ButtonVariant,
			callback: () => {
				takeOverPoll()
			},
		},
	],
}

async function toggleSubMenu(action: 'addToGroup' | 'removeFromGroup' | null = null) {
	subMenu.value = subMenu.value === action ? null : action
}

async function removePollFromGroup(pollId: number, pollGroupId: number) {
	subMenu.value = null
	try {
		await pollGroupsStore.removePollFromGroup({
			pollId,
			pollGroupId,
		})
		if (!pollGroupsStore.currentPollGroup) {
			showInfo(t(
				'polls',
				'The poll group was deleted by removing the last member.',
			))
			if (route.meta.groupPage) {
				router.push({ name: 'root' })
			}
		}
	} catch {
		showError(t('polls', 'Error removing poll from group.'))
	}
}

async function addPollToPollGroup(pollId: number, pollGroupId: number) {
	subMenu.value = null
	pollGroupsStore.addPollToPollGroup({
		pollId,
		pollGroupId,
	})
}

async function addPollToNewPollGroup(pollId: number) {
	if (!newGroupTitle.value.trim()) {
		return
	}

	try {
		await pollGroupsStore.addPollToPollGroup({
			pollId,
			groupTitle: newGroupTitle.value.trim(),
		})
		newGroupTitle.value = ''
		subMenu.value = null
	} catch {
		showError(t('polls', 'Error creating new poll group.'))
	}
}

async function toggleArchive() {
	try {
		await pollsStore.toggleArchive({ pollId: poll.id })
	} catch {
		showError(t('polls', 'Error archiving/restoring poll.'))
	}
}

async function clonePoll() {
	try {
		await pollsStore.clone({ pollId: poll.id })
	} catch {
		showError(t('polls', 'Error cloning poll.'))
	}
}

async function takeOverPoll(): Promise<void> {
	if (!sessionStore.currentUser.isAdmin) {
		return
	}

	try {
		await pollsStore.takeOver({ pollId: poll.id })
	} catch {
		showError(t('polls', 'Error taking over poll.'))
	}
}
</script>

<template>
	<NcActions forceMenu>
		<template v-if="subMenu">
			<NcActionButton
				:aria-label="t('polls', 'Back')"
				:name="t('polls', 'Back')"
				@click="subMenu = null">
				<template #icon>
					<IconArrowLeft :size="16" />
				</template>
			</NcActionButton>
		</template>

		<template v-else>
			<NcActionButton
				v-show="
					poll.permissions.view && sessionStore.appPermissions.pollCreation
				"
				:name="t('polls', 'Clone poll')"
				:aria-label="t('polls', 'Clone poll')"
				closeAfterClick
				@click="clonePoll()">
				<template #icon>
					<ClonePollIcon />
				</template>
			</NcActionButton>

			<NcActionButton
				v-show="
					(adminAccess || poll.permissions.edit) && !poll.status.isArchived
				"
				:name="t('polls', 'Archive poll')"
				:aria-label="t('polls', 'Archive poll')"
				closeAfterClick
				@click="toggleArchive()">
				<template #icon>
					<ArchivePollIcon />
				</template>
			</NcActionButton>

			<NcActionButton
				v-show="
					(adminAccess || poll.permissions.edit) && poll.status.isArchived
				"
				:name="t('polls', 'Restore poll')"
				:aria-label="t('polls', 'Restore poll')"
				closeAfterClick
				@click="toggleArchive()">
				<template #icon>
					<RestorePollIcon />
				</template>
			</NcActionButton>

			<NcActionButton
				v-show="adminAccess"
				:name="t('polls', 'Take over')"
				:aria-label="t('polls', 'Take over')"
				closeAfterClick
				@click="showTakeOverDialog = true">
				<template #icon>
					<PlusIcon />
				</template>
			</NcActionButton>

			<NcActionButton
				v-show="adminAccess || poll.permissions.edit"
				class="danger"
				:name="t('polls', 'Delete poll')"
				:aria-label="t('polls', 'Delete poll')"
				closeAfterClick
				@click="showDeleteDialog = true">
				<template #icon>
					<DeletePollIcon />
				</template>
			</NcActionButton>

			<NcActionButton
				v-show="adminAccess || poll.permissions.edit"
				class="danger"
				:name="t('polls', 'Transfer poll ownership')"
				:aria-label="t('polls', 'Transfer poll ownership')"
				closeAfterClick
				@click="showTransferDialog = true">
				<template #icon>
					<TransferPollIcon />
				</template>
			</NcActionButton>

			<NcActionButton
				v-show="poll.permissions.edit"
				isMenu
				name="Add to group"
				@click="toggleSubMenu('addToGroup')">
				<template #icon>
					<PlusIcon />
				</template>
			</NcActionButton>

			<NcActionButton
				v-show="poll.permissions.edit && poll.pollGroups.length > 0"
				isMenu
				name="Remove from group"
				@click="toggleSubMenu('removeFromGroup')">
				<template #icon>
					<MinusIcon />
				</template>
			</NcActionButton>
		</template>

		<template v-if="subMenu === 'addToGroup'">
			<NcActionButton
				v-for="pollGroup in pollGroupsStore.addablePollGroups(poll.id)"
				:key="`add-${pollGroup.id}`"
				:name="pollGroup.name"
				@click="addPollToPollGroup(poll.id, pollGroup.id)" />
			<NcActionInput
				v-if="sessionStore.appPermissions.pollCreation"
				v-model="newGroupTitle"
				:name="t('polls', 'Create new group')"
				:aria-label="t('polls', 'Create new group')"
				:placeholder="t('polls', 'New group name')"
				@submit="addPollToNewPollGroup(poll.id)" />
		</template>

		<template v-if="subMenu === 'removeFromGroup'">
			<NcActionButton
				v-for="pollGroupId in poll.pollGroups"
				:key="`remove-${pollGroupId}`"
				:name="pollGroupsStore.getPollGroupName(pollGroupId)"
				@click="removePollFromGroup(poll.id, pollGroupId)" />
		</template>
	</NcActions>

	<NcDialog v-model:open="showTakeOverDialog" v-bind="takeOverDialog" />

	<TransferPollDialog
		v-model="showTransferDialog"
		:poll="poll"
		@close="showTransferDialog = false" />

	<DeletePollDialog
		v-model="showDeleteDialog"
		:poll="poll"
		@close="showDeleteDialog = false" />
</template>
