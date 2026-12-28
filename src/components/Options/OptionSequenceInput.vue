<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { Sequence } from '@/stores/options.types'

import { t } from '@nextcloud/l10n'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import InputDiv from '../Base/modules/InputDiv.vue'
import { getDateTimeOptions } from '@/helpers/modules/dateHelpers'

interface Props {
	allDay?: boolean
	minRepetitions?: number
	minStepWidth?: number | undefined
	useNumModifiers?: boolean
}

const sequence = defineModel<Sequence>({ required: true })

const {
	allDay = false,
	minRepetitions = 0,
	minStepWidth = undefined,
	useNumModifiers = false,
} = defineProps<Props>()
</script>

<template>
	<div class="repetition-input-wrapper">
		<InputDiv
			v-model="sequence.repetitions"
			:label="t('polls', 'Repetitions')"
			:numMin="minRepetitions"
			:useNumModifiers="useNumModifiers"
			type="number"
			inputmode="numeric" />

		<InputDiv
			v-if="sequence.repetitions > 0"
			v-model="sequence.stepWidth"
			:label="t('polls', 'Step width')"
			:numMin="minStepWidth"
			:useNumModifiers="useNumModifiers"
			type="number"
			inputmode="numeric" />
	</div>

	<NcSelect
		v-if="sequence.repetitions > 0"
		v-model="sequence.unit"
		class="time-unit"
		:inputLabel="t('polls', 'Step unit')"
		:clearable="false"
		:filterable="false"
		:options="getDateTimeOptions(allDay)"
		label="name" />
</template>
