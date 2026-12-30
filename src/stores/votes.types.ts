/*!
 * SPDX-FileCopyrightText: 2025 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Chunking, User } from '../Types/index.ts'

export type Answer = 'yes' | 'no' | 'maybe' | ''
export type AnswerSymbol = '✔' | '❌' | '❔' | ''

/**
 * Reason of a rejected vote, see VoteLimitExceededException
 */
export type VoteLimitReason = 'optionLimit' | 'voteLimit'

export type Vote = {
	id: number
	pollId: number
	optionText: string
	answer: Answer
	answerSymbol: AnswerSymbol
	deleted: number
	optionId: number
	user: User
}

export type VotesStore = {
	votes: Vote[]
	sortByOption: number
	meta: {
		chunks: Chunking
	}
}
