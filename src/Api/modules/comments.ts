/*!
 * SPDX-FileCopyrightText: 2022 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { AxiosResponse } from '@nextcloud/axios'
import type { Comment } from '../../stores/comments.types'

import { createCancelTokenHandler, httpInstance } from './HttpApi.js'

// eslint-disable-next-line prefer-const -- assigned below, after `comments` is fully defined
let cancelTokenHandlerObject: ReturnType<typeof createCancelTokenHandler>

const comments = {
	getComments(pollId: number): Promise<AxiosResponse<{ comments: Comment[] }>> {
		return httpInstance.request({
			method: 'GET',
			url: `poll/${pollId}/comments`,
			params: { time: +new Date() },
			signal: cancelTokenHandlerObject[
				this.getComments.name
			].handleRequestCancellation().signal,
		})
	},
	addComment(
		pollId: number,
		message: string,
		confidential: boolean = false,
	): Promise<AxiosResponse<{ comment: Comment }>> {
		return httpInstance.request({
			method: 'POST',
			url: `poll/${pollId}/comment`,
			data: { message, confidential },
			params: { time: +new Date() },
			signal: cancelTokenHandlerObject[
				this.addComment.name
			].handleRequestCancellation().signal,
		})
	},

	deleteComment(commentId: number): Promise<AxiosResponse<{ comment: Comment }>> {
		return httpInstance.request({
			method: 'DELETE',
			url: `comment/${commentId}`,
			params: { time: +new Date() },

			signal: cancelTokenHandlerObject[
				this.deleteComment.name
			].handleRequestCancellation().signal,
		})
	},
	restoreComment(commentId: number): Promise<AxiosResponse<{ comment: Comment }>> {
		return httpInstance.request({
			method: 'PUT',
			url: `comment/${commentId}/restore`,
			params: { time: +new Date() },

			signal: cancelTokenHandlerObject[
				this.restoreComment.name
			].handleRequestCancellation().signal,
		})
	},
}

cancelTokenHandlerObject = createCancelTokenHandler(comments)

export default comments
