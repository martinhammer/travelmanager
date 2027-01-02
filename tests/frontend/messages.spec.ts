import { describe, expect, it } from 'vitest'
import type { BookingSummary, Message, MessageAttachment, MessageSummary } from '../../src/api'
import {
	hasDetails,
	isDiscardable,
	discardAction,
	isDiscarded,
	statusLozenge,
	messageDetails,
	messageNotices,
	messageStatusLabel,
	passesMessageFilter,
	readAttachments,
	retryable,
	unresolved,
} from '../../src/messages'

// Only the field messageNotices reads; the rest of a booking is irrelevant here.
const created = (hasPossibleDuplicate: boolean): BookingSummary =>
	({ id: 1, hasPossibleDuplicate }) as BookingSummary

// A list row and the full message in one, so the helpers for either can take it.
const message = (overrides: Partial<Message & MessageSummary> = {}): Message & MessageSummary => ({
	id: 1,
	mailbox: 'INBOX',
	messageId: '<abc@example.com>',
	subject: 'Your booking',
	sender: 'KLM <noreply@klm.com>',
	status: 'processed',
	failureKind: null,
	issueReasons: [],
	relatedBookingIds: [],
	attachments: [],
	error: null,
	lastResponse: null,
	hasResponse: false,
	attempts: 1,
	canRetry: true,
	discarded: false,
	updateState: null,
	canRestore: false,
	sentAt: null,
	processedAt: null,
	...overrides,
})

describe('unresolved', () => {
	it('is about the status alone, whatever the user decided', () => {
		expect(unresolved(message({ status: 'dropped', discarded: true }))).toBe(true)
	})

	it('is false for a row that never asked for anything', () => {
		expect(unresolved(message({ status: 'processed' }))).toBe(false)
		expect(unresolved(message({ status: 'no_booking' }))).toBe(false)
	})
})

describe('isDiscardable', () => {
	it('covers every email that made no booking and concerns none', () => {
		const offered = ['queued', 'processing', 'processed', 'related', 'unmatched', 'failed', 'dropped', 'no_booking']
			.filter((status) => isDiscardable(message({ status })))
		expect(offered).toEqual(['failed', 'dropped', 'no_booking'])
	})
})

describe('isDiscarded', () => {
	it('is the user\'s decision, or an update of a booking that was not found', () => {
		expect(isDiscarded(message({ status: 'dropped', discarded: true }))).toBe(true)
		expect(isDiscarded(message({ status: 'unmatched' }))).toBe(true)
		expect(isDiscarded(message({ status: 'related' }))).toBe(false)
		expect(isDiscarded(message({ status: 'related', updateState: 'rejected' }))).toBe(true)
	})
})

describe('statusLozenge', () => {
	const of = (overrides: Partial<MessageSummary>) => {
		const { label, isWarning } = statusLozenge(message(overrides))
		return isWarning ? `${label} (amber)` : label
	}

	it('says what became of an update instead of that the booking existed', () => {
		expect(of({ status: 'related' })).toBe('Existing booking')
		expect(of({ status: 'related', updateState: 'pending' })).toBe('Update pending (amber)')
		expect(of({ status: 'related', updateState: 'applied' })).toBe('Update applied')
		expect(of({ status: 'related', updateState: 'rejected' })).toBe('Update rejected')
		expect(of({ status: 'unmatched' })).toBe('Update rejected')
	})

	it('is amber for a problem until it is discarded', () => {
		expect(of({ status: 'dropped' })).toBe('Invalid (amber)')
		expect(of({ status: 'dropped', discarded: true })).toBe('Invalid')
		expect(of({ status: 'processed' })).toBe('New booking')
	})
})

describe('discardAction', () => {
	const of = (overrides: Partial<MessageSummary>) => discardAction(message(overrides))

	it('offers Discard where there is nothing else to do', () => {
		expect(of({ status: 'failed' })).toBe('discard')
		expect(of({ status: 'no_booking' })).toBe('discard')
		expect(of({ status: 'processed' })).toBeNull()
		expect(of({ status: 'related', updateState: 'pending' })).toBeNull()
	})

	it('offers Restore only where something would come back', () => {
		expect(of({ status: 'failed', discarded: true, canRestore: true })).toBe('restore')
		expect(of({ status: 'related', updateState: 'rejected', canRestore: true })).toBe('restore')
		// It closed itself, or the booking was never found.
		expect(of({ status: 'related', updateState: 'rejected' })).toBeNull()
		expect(of({ status: 'unmatched' })).toBeNull()
		// One of its two updates still waits, so it is not under Discarded.
		expect(of({ status: 'related', updateState: 'pending', canRestore: true })).toBeNull()
	})
})

describe('retryable', () => {
	it('needs a retained body', () => {
		expect(retryable(message({ status: 'failed', canRetry: true }))).toBe(true)
		expect(retryable(message({ status: 'failed', canRetry: false }))).toBe(false)
	})

	it('does not offer a retry while a task is still in flight', () => {
		const inFlight = message({ status: 'processing', canRetry: true })
		expect(retryable(inFlight)).toBe(false)
		// ...but the button is still rendered (disabled), so the control does not
		// vanish mid-run — canRetry drives visibility, retryable drives enablement.
		expect(inFlight.canRetry).toBe(true)
	})

	it('does not offer a retry while the message is queued either', () => {
		// It is already on its way; a second attempt would put two tasks in flight
		// for one email, and the backend refuses it.
		expect(retryable(message({ status: 'queued', canRetry: true }))).toBe(false)
	})
})

describe('messageStatusLabel', () => {
	it('words the two zero-booking outcomes differently', () => {
		expect(messageStatusLabel('no_booking')).not.toBe(messageStatusLabel('dropped'))
	})

	it('tells queued apart from sent', () => {
		expect(messageStatusLabel('queued')).toBe('Queued')
		expect(messageStatusLabel('queued')).not.toBe(messageStatusLabel('processing'))
	})

	it('falls back to the raw status it does not know', () => {
		expect(messageStatusLabel('something_new')).toBe('something_new')
	})
})

describe('messageNotices', () => {
	it('explains why a queued message is waiting, so it does not read as stuck', () => {
		const notices = messageNotices(message({ status: 'queued', attempts: 0 }))
		expect(notices).toHaveLength(1)
		expect(notices[0].type).toBe('info')
		expect(notices[0].text).toContain('waiting to be sent to the model')
	})

	it('explains a related row as information, not a fault', () => {
		const [notice] = messageNotices(message({ status: 'related' }))
		expect(notice.type).toBe('info')
		expect(notice.text).toContain('a booking you already have')
	})

	it('asks to check the dates when a made-up year was put right', () => {
		const notices = messageNotices(message({ status: 'processed', issueReasons: ['corrected_year'] }))
		expect(notices).toHaveLength(1)
		expect(notices[0].text).toContain('Check that the dates are right')
	})

	it('says a retry may help when the changed booking was not found', () => {
		const [notice] = messageNotices(message({ status: 'unmatched' }))
		expect(notice.type).toBe('info')
		expect(notice.text).toContain('retry this one')
	})

	it('warns rather than informs when bookings were rejected', () => {
		expect(messageNotices(message({ status: 'dropped' }))[0].type).toBe('warning')
	})

	it('warns when a booking this email made may be the same as another', () => {
		// Read off the booking, not the message: the matcher kept the booking
		// rather than suppress it on ambiguous evidence, and the group is what the
		// user has to settle.
		const notices = messageNotices(message(), [created(false), created(true)])
		expect(notices).toHaveLength(1)
		expect(notices[0].type).toBe('warning')
		expect(notices[0].text).toContain('may be the same')
	})

	it('says nothing for an email whose bookings have nothing to be compared with', () => {
		expect(messageNotices(message(), [created(false)])).toEqual([])
	})

	it('does not call a related row a possible duplicate — nothing was saved', () => {
		const notices = messageNotices(message({ status: 'related', relatedBookingIds: [12] }))
		expect(notices).toHaveLength(1)
		expect(notices[0].text).toContain('a booking you already have')
	})

	it('warns that bookings may be missing when part of a response was lost, whatever the status', () => {
		// A saved booking does not mean the email's other bookings were read.
		const notices = messageNotices(message({ status: 'processed', issueReasons: ['repaired_json', 'incomplete_json'] }))
		expect(notices.map((n) => n.type)).toEqual(['warning', 'warning'])
		expect(notices[1].text).toContain('may be missing')
	})

	it('reassures on an email that genuinely held no booking', () => {
		expect(messageNotices(message({ status: 'no_booking' }))[0].type).toBe('info')
	})

	it('reports a classified failure as an error', () => {
		const [notice] = messageNotices(message({ status: 'failed', failureKind: 'provider' }))
		expect(notice.type).toBe('error')
		expect(notice.text).toBe('No response from AI provider')
	})

	it('reports an email with no readable text as our failure, not the model\'s verdict', () => {
		const notices = messageNotices(message({ status: 'failed', failureKind: 'no_text' }))
		expect(notices).toHaveLength(1)
		expect(notices[0].type).toBe('error')
		expect(notices[0].text).toMatch(/not sent to the model/)
	})

	it('says an email that could not be read was skipped', () => {
		const notices = messageNotices(message({ status: 'failed', failureKind: 'read' }))
		expect(notices).toHaveLength(1)
		expect(notices[0].type).toBe('error')
		expect(notices[0].text).toMatch(/skipped/)
	})

	it('says nothing for a clean extraction', () => {
		expect(messageNotices(message({ status: 'processed' }))).toEqual([])
	})

	it('surfaces a repaired response even on a successful row', () => {
		// The whole point: a repair is invisible in the status, and a rising
		// repair rate is the early warning of a degrading model.
		const notices = messageNotices(message({ status: 'processed', issueReasons: ['repaired_json'] }))
		expect(notices).toHaveLength(1)
		expect(notices[0].type).toBe('warning')
		expect(notices[0].text).toContain('repaired')
	})

	it('stacks a failure and a repair, most urgent first', () => {
		const notices = messageNotices(message({
			status: 'dropped',
			failureKind: 'validation',
			issueReasons: ['repaired_json', 'missing_departure'],
		}))
		expect(notices.map((n) => n.type)).toEqual(['error', 'warning', 'warning'])
	})

	it('ignores issue reasons that carry no notice of their own', () => {
		expect(messageNotices(message({ issueReasons: ['partial_segments'] }))).toEqual([])
	})
})

describe('messageDetails', () => {
	it('pairs the error with what the model actually returned', () => {
		const block = messageDetails(message({
			status: 'failed',
			error: 'No JSON object found in LLM response',
			lastResponse: '{"bookings": [{"type": "car_rental"}]}',
		}))
		expect(block).toContain('No JSON object found in LLM response')
		expect(block).toContain('--- Raw model response ---')
		expect(block).toContain('"type": "car_rental"')
	})

	it('says so explicitly when no response was recorded', () => {
		expect(messageDetails(message({ lastResponse: null }))).toContain('(no response recorded)')
	})

	it('offers nothing to expand on a clean row', () => {
		expect(hasDetails(message())).toBe(false)
		expect(hasDetails(message({ hasResponse: true }))).toBe(true)
	})
})

const attachment = (overrides: Partial<MessageAttachment> = {}): MessageAttachment => ({
	filename: 'e-ticket.pdf',
	pages: 2,
	pagesRead: 2,
	chars: 3591,
	outcome: 'read',
	truncated: false,
	...overrides,
})

describe('attachment notices', () => {
	it('names every file whose text went to the model, in one note', () => {
		const notices = messageNotices(message({
			attachments: [attachment(), attachment({ filename: 'invoice.pdf', pages: 1, pagesRead: 1 })],
		}))
		expect(notices).toEqual([{
			type: 'info',
			text: 'The text of 2 PDF attachments was sent to the model with this email: e-ticket.pdf (2 pages), invoice.pdf (1 page).',
		}])
	})

	it('says when only the first pages were read', () => {
		const notices = messageNotices(message({
			attachments: [attachment({ filename: 'terms.pdf', pages: 40, pagesRead: 10, truncated: true })],
		}))
		expect(notices[1]).toEqual({ type: 'info', text: 'Only the first 10 of 40 pages of "terms.pdf" were read.' })
	})

	it('says when a long text was cut', () => {
		const notices = messageNotices(message({ attachments: [attachment({ truncated: true })] }))
		expect(notices[1].text).toBe('"e-ticket.pdf" is long, so only the start of its text was sent.')
	})

	it('warns about each file that was not read, so none vanishes without trace', () => {
		const outcomes = ['no_text', 'encrypted', 'failed', 'crashed', 'too_large', 'too_many']
		const notices = messageNotices(message({
			attachments: outcomes.map((outcome) => attachment({ outcome, pages: null, pagesRead: null, chars: null })),
		}))
		expect(notices.map((n) => n.type)).toEqual(outcomes.map(() => 'warning'))
		expect(notices[0].text).toContain('probably a scanned document')
	})

	it('reports the administrator\'s switch as information, not a fault', () => {
		const [notice] = messageNotices(message({ attachments: [attachment({ outcome: 'disabled' })] }))
		expect(notice.type).toBe('info')
		expect(notice.text).toContain('turned off by the administrator')
	})

	it('names an unnamed file as such', () => {
		const [notice] = messageNotices(message({ attachments: [attachment({ filename: null, outcome: 'encrypted' })] }))
		expect(notice.text).toMatch(/^An unnamed PDF is encrypted/)
	})

	it('follows the failure it explains', () => {
		const notices = messageNotices(message({
			status: 'failed',
			failureKind: 'no_text',
			attachments: [attachment({ outcome: 'no_text' })],
		}))
		expect(notices.map((n) => n.type)).toEqual(['error', 'warning'])
	})

	it('adds nothing for an email without attachments', () => {
		expect(messageNotices(message())).toEqual([])
	})

	it('counts only the files that were read as included', () => {
		expect(readAttachments(message({
			attachments: [attachment(), attachment({ outcome: 'no_text' })],
		}))).toHaveLength(1)
	})
})

describe('passesMessageFilter', () => {
	const passing = (overrides: Partial<MessageSummary>): string[] =>
		['all', 'waiting', 'attention', 'bookings', 'no_booking', 'discarded']
			.filter((filter) => passesMessageFilter(filter, message(overrides)))

	it('agrees with the server on every chip', () => {
		expect(passing({ status: 'queued' })).toEqual(['all', 'waiting'])
		expect(passing({ status: 'processing' })).toEqual(['all', 'waiting'])
		expect(passing({ status: 'failed' })).toEqual(['all', 'attention'])
		expect(passing({ status: 'dropped' })).toEqual(['all', 'attention'])
		expect(passing({ status: 'processed' })).toEqual(['all', 'bookings'])
		expect(passing({ status: 'related' })).toEqual(['all', 'bookings'])
		expect(passing({ status: 'no_booking' })).toEqual(['all', 'no_booking'])
		expect(passing({ status: 'unmatched' })).toEqual(['all', 'discarded'])
	})

	it('moves an email about a booking to Discarded once every update is rejected', () => {
		expect(passing({ status: 'related', updateState: 'pending' })).toEqual(['all', 'bookings'])
		expect(passing({ status: 'related', updateState: 'applied' })).toEqual(['all', 'bookings'])
		expect(passing({ status: 'related', updateState: 'rejected' })).toEqual(['all', 'discarded'])
	})

	it('moves a discarded message out of its own chip', () => {
		for (const status of ['failed', 'dropped', 'processed', 'related', 'no_booking']) {
			expect(passing({ status, discarded: true })).toEqual(['all', 'discarded'])
		}
		// On its way to the model again, so it is not settled yet.
		expect(passing({ status: 'queued', discarded: true })).toEqual(['all', 'waiting'])
	})
})
