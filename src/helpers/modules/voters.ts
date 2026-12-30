/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Vote } from '../../stores/votes.types'
import type { User } from '../../Types/index.ts'

type VotersResponse = {
	/** The voter is the position in the list of voters */
	votes: (Omit<Vote, 'user'> & { voter: number })[]
	voters: User[]
}

/**
 * Add the users to the votes. The response contains every voter only once.
 *
 * @param data Response with votes and voters
 */
export function assignVoters<T extends VotersResponse>(data: T): Omit<T, 'votes' | 'voters'> & { votes: Vote[] } {
	const { voters, votes, ...rest } = data

	return {
		...rest,
		votes: votes.map(({ voter, ...vote }) => ({ ...vote, user: voters[voter] })),
	}
}
