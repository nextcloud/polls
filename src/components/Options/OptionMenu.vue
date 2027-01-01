<!--
  - SPDX-FileCopyrightText: 2018 Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { Option } from '../../stores/options.types'

import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionText from '@nextcloud/vue/components/NcActionText'
import CloneDateIcon from 'vue-material-design-icons/CalendarMultiple.vue'
import ConfirmIcon from 'vue-material-design-icons/CheckboxBlankOutline.vue'
import UnconfirmIcon from 'vue-material-design-icons/CheckboxMarkedOutline.vue'
import RestoreIcon from 'vue-material-design-icons/RecycleVariant.vue'
import OptionSortIcon from 'vue-material-design-icons/SortBoolAscendingVariant.vue'
import DeleteIcon from 'vue-material-design-icons/TrashCanOutline.vue'
import NcModal from '../Base/modules/CustomNcModal.vue'
import OptionCloneDate from './OptionCloneDate.vue'
import { useOptionsStore } from '../../stores/options.ts'
import { usePollStore } from '../../stores/poll.ts'
import { useVotesStore } from '../../stores/votes.ts'

interface Props {
	option: Option
	useSort?: boolean
}

const { option, useSort = false } = defineProps<Props>()

const pollStore = usePollStore()
const optionsStore = useOptionsStore()
const votesStore = useVotesStore()

const cloneModal = ref(false)

const deleteOrRestoreStaticText = computed(() => option.deleted ? t('polls', 'Restore option') : t('polls', 'Delete option'))

const deleteAllowed = computed(() => (option.isOwner || pollStore.permissions.edit) && !pollStore.isClosed)
const confirmAllowed = computed(() => !option.deleted && pollStore.isClosed && pollStore.permissions.edit)
const cloneAllowed = computed(() => pollStore.type === 'datePoll'
	&& !option.deleted
	&& !pollStore.isClosed
	&& pollStore.permissions.edit)
const proposalHint = computed(() => {
	if (!option.owner || option.isOwner) {
		return null
	}

	return option.owner
		? t('polls', "{displayName}'s proposal", {
				displayName: option.owner.displayName,
			})
		: ''
})

/**
 *
 */
function cloneOptionModal() {
	cloneModal.value = true
}

/**
 *
 */
function deleteRestoreOption() {
	if (option.deleted) {
		optionsStore.restore({ option })
		return
	}
	optionsStore.delete({ option })
}

/**
 *
 */
function confirmOption() {
	optionsStore.confirm({ option })
}
</script>

<template>
	<NcActions class="option-menu">
		<NcActionText v-if="proposalHint" :name="proposalHint" />

		<NcActionButton
			v-if="deleteAllowed"
			:name="deleteOrRestoreStaticText"
			:aria-label="deleteOrRestoreStaticText"
			closeAfterClick
			@click="deleteRestoreOption()">
			<template #icon>
				<DeleteIcon v-if="!option.deleted" />
				<RestoreIcon v-else />
			</template>
		</NcActionButton>

		<NcActionButton
			v-if="cloneAllowed"
			:name="t('polls', 'Clone option')"
			:aria-label="t('polls', 'Clone option')"
			closeAfterClick
			@click="cloneOptionModal()">
			<template #icon>
				<CloneDateIcon />
			</template>
		</NcActionButton>

		<NcActionButton
			v-if="confirmAllowed"
			:name="
				option.confirmed
					? t('polls', 'Unconfirm option')
					: t('polls', 'Confirm option')
			"
			closeAfterClick
			@click="confirmOption()">
			<template #icon>
				<UnconfirmIcon v-if="option.confirmed" />
				<ConfirmIcon v-else />
			</template>
			{{
				option.confirmed
					? t('polls', 'Unconfirm option')
					: t('polls', 'Confirm option')
			}}
		</NcActionButton>

		<NcActionButton
			v-if="useSort && pollStore.permissions.edit"
			closeAfterClick
			:name="t('polls', 'Sort by answers of this option')"
			:aria-label="t('polls', 'Sort by answers of this option')"
			@click="votesStore.setSort({ optionId: option.id })">
			<template #icon>
				<OptionSortIcon />
			</template>
		</NcActionButton>
	</NcActions>

	<NcModal v-if="cloneModal" size="normal" noClose>
		<OptionCloneDate
			:option="option"
			@close="cloneModal = false" />
	</NcModal>
</template>
