<!--
  - SPDX-FileCopyrightText: 2025 Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { AxiosError } from '@nextcloud/axios'
import type { Option } from '../../stores/options.types'
import type { Answer, VoteLimitReason } from '../../stores/votes.types'
import type { User } from '../../Types/index.ts'

import { showError, showSuccess } from '@nextcloud/dialogs/toast'
import { t } from '@nextcloud/l10n'
import debounce from 'lodash/debounce'
import { computed, onUnmounted } from 'vue'
import VoteIndicator from './VoteIndicator.vue'
import { usePollStore } from '../../stores/poll.ts'
import { useVotesStore } from '../../stores/votes.ts'

interface Props {
	option: Option
	user: User
}

export type richAnswer = {
	name: Answer
	translated: string
}

const { option, user } = defineProps<Props>()

const richAnswers: { [key in Answer]: richAnswer } = {
	yes: { name: 'yes', translated: t('polls', 'Yes') },
	maybe: { name: 'maybe', translated: t('polls', 'Maybe') },
	no: { name: 'no', translated: t('polls', 'No') },
	'': { name: '', translated: t('polls', 'No answer') },
}

const pollStore = usePollStore()
const votesStore = useVotesStore()

const vote = computed(() => votesStore.getVote({
	option,
	user,
}))

const nextAnswer = computed<richAnswer>(() => {
	if (['no', ''].includes(vote.value.answer)) {
		return richAnswers.yes
	}

	if (vote.value.answer === 'yes' && pollStore.configuration.allowMaybe) {
		return richAnswers.maybe
	}

	return pollStore.configuration.useNo ? richAnswers.no : richAnswers['']
})

/**
 * Tell the user, which limit prevented saving the vote
 *
 * @param error Error of the failed request
 */
function getErrorMessage(error: AxiosError<{ reason?: VoteLimitReason }>): string {
	switch (error.response?.data?.reason) {
		case 'optionLimit':
			// TRANSLATORS The number of "Yes" votes per option is limited. Other participants already took all of them for this option.
			return t('polls', 'This option has no free slots left.')
		case 'voteLimit':
			// TRANSLATORS The number of "Yes" votes per participant is limited. The current user already used all of their "Yes" votes in this poll.
			return t('polls', 'You have no votes left.')
		default:
			return t('polls', 'Error saving vote')
	}
}

const debouncedSave = debounce(async (answer: Answer) => {
	try {
		await votesStore.set({
			option,
			setTo: answer,
		})
		showSuccess(t('polls', 'Vote saved'), { timeout: 2000 })
	} catch (error) {
		showError(getErrorMessage(error as AxiosError<{ reason?: VoteLimitReason }>))
	}
}, 300)

onUnmounted(() => {
	debouncedSave.cancel()
})

function setVote() {
	const answer = nextAnswer.value.name
	votesStore.setOptimistic({ option, setTo: answer })
	debouncedSave(answer)
}
</script>

<template>
	<button
		class="vote-button active"
		:class="[vote.answer]"
		:aria-label="
			t('polls', 'Click to vote with {nextAnswer} for option {option}', {
				option: option.text,
				nextAnswer: nextAnswer.translated,
			})
		"
		@click="setVote()">
		<VoteIndicator :answer="vote.answer" />
	</button>
</template>

<style lang="scss" scoped>
button.vote-button {
	flex: 0;
	display: flex;
	align-items: center;
	justify-content: center;
	transition: all 0.4s ease-in-out;
	background-clip: content-box;
	background-color: transparent;
	border: none;
	margin: 0;
	padding: 0;
	width: max-content;

	&:hover,
	&:focus {
		background-color: inherit;
		border: none;
		margin: 0;
		padding: 0;
	}
}
</style>
