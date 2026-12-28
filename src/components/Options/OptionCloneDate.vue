<!--
  - SPDX-FileCopyrightText: 2018 Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { Option, Sequence } from '@/stores/options.types'

import { t } from '@nextcloud/l10n'
import { DateTime } from 'luxon'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import OptionSequenceInput from './OptionSequenceInput.vue'
import OptionsPreviewBox from './OptionsPreviewBox.vue'
import { getDatesFromOption } from '@/composables/optionDateTime'
import { dateTimeUnitsKeyed } from '@/helpers/modules/dateHelpers'
import { useOptionsStore } from '@/stores/options'
import { usePollStore } from '@/stores/poll'
import { useSessionStore } from '@/stores/session'

const { option } = defineProps<{ option: Option }>()

const emit = defineEmits(['close'])

const optionsStore = useOptionsStore()
const pollStore = usePollStore()
const sessionStore = useSessionStore()

const sequence = ref<Sequence>({
	unit: dateTimeUnitsKeyed.week,
	stepWidth: 1,
	repetitions: 1,
})

const dateBaseOptionString = computed(() => option.getDateTime()
	.setZone(sessionStore.currentTimezoneName)
	.toLocaleString(DateTime.DATETIME_FULL))

const allDay = computed(() => getDatesFromOption(option, sessionStore.currentTimezoneName).isFullDays)

/**
 * The timezone of the poll or the user, if it differs from the current one
 */
const otherTimeZoneName = computed(() => [
	pollStore.getTimezoneName,
	Intl.DateTimeFormat().resolvedOptions().timeZone,
].find((timezone) => timezone !== sessionStore.currentTimezoneName))

/**
 *
 */
function createSequence() {
	optionsStore.sequence({
		option,
		sequence: sequence.value,
	})
	emit('close')
}
</script>

<template>
	<div class="screen-container">
		<div class="edit-container option-clone-date">
			<div class="header-container">
				<h2>{{ t('polls', 'Clone to option sequence') }}</h2>
			</div>

			<div>
				<p>
					{{
						t(
							'polls',
							'Create a sequence of date options starting with {dateOption}.',
							{ dateOption: dateBaseOptionString },
						)
					}}
				</p>
			</div>

			<div class="select-container">
				<OptionSequenceInput
					v-model="sequence"
					:allDay="allDay"
					:minRepetitions="1"
					useNumModifiers />
			</div>

			<div class="preview-container">
				<h2>{{ t('polls', 'Preview') }}</h2>

				<OptionsPreviewBox
					:option="option"
					:sequence="sequence"
					:timezone="sessionStore.currentTimezoneName"
					:otherTimeZone="otherTimeZoneName" />

				<div class="modal__buttons">
					<NcButton @click="emit('close')">
						{{ t('polls', 'Cancel') }}
					</NcButton>

					<NcButton variant="primary" @click="createSequence()">
						{{ t('polls', 'Add') }}
					</NcButton>
				</div>
			</div>
		</div>
	</div>
</template>

<style lang="scss" scoped>
p {
	padding-block-end: 1rem;
}
</style>
