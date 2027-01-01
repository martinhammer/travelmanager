import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'

// NB: interpolate the path directly rather than passing it as a {param}, because
// generateOcsUrl runs encodeURIComponent on params (escape defaults to true),
// which would turn the slash in multi-segment paths (e.g. "dev/logs") into
// "%2F" and break route matching. All callers pass app-controlled paths with
// numeric ids, so no escaping is needed here.
const base = (path: string): string => generateOcsUrl(`apps/travelmanager/api/${path}`)

/** A local wall-clock instant + informational place/timezone (no tz conversion, V8). */
export interface WhenWhere {
	local?: string | null
	location?: string | null
	timezone?: string | null
}

export interface Passenger {
	name?: string | null
	frequentFlyer?: string | null
	/** e-ticket number for this passenger. One PNR can hold several. */
	ticketNumber?: string | null
	/**
	 * Not asked for — a seat belongs to a leg, so the schema puts it on the
	 * segment. Read anyway: coach emails print the seat inside the passenger's
	 * own block, and a model that follows the email's layout rather than ours
	 * should not cause the seat to vanish from the card.
	 */
	seat?: string | null
	baggage?: string | null
}

/** Who sits where on one leg. Eurostar states this per passenger per leg. */
export interface SeatAssignment {
	passenger?: string | null
	coach?: string | null
	seat?: string | null
}

/**
 * One timed hop between two places — a flight leg, a train leg, a coach leg.
 *
 * One interface for all three because `details` is loose JSON and the shapes
 * genuinely overlap: everything but the last four fields is common. The
 * type-specific tail is optional on both sides rather than split into two
 * interfaces, which would force `BookingDetails` to intersect two conflicting
 * `segments` array types.
 */
export interface JourneySegment {
	carrier?: string | null
	operatingCarrier?: string | null
	origin?: string | null
	destination?: string | null
	departureLocal?: string | null
	departureTimezone?: string | null
	arrivalLocal?: string | null
	arrivalTimezone?: string | null
	seat?: string | null
	/* Flight */
	flightNumber?: string | null
	cabinClass?: string | null
	terminal?: string | null
	gate?: string | null
	/* Train / bus */
	serviceNumber?: string | null
	fareClass?: string | null
	platform?: string | null
	/**
	 * Seat per passenger on this leg. A seat is a fact about a passenger *and* a
	 * leg, and a rail booking states the whole matrix — two travellers over an
	 * outbound and a return is four different seats. The scalar `seat`/`coach`
	 * above stay readable for older rows and for tickets that name no passenger.
	 */
	seats?: SeatAssignment[]
	coach?: string | null
	/** Called off by an update the user applied, while the rest of the booking stands. */
	cancelled?: boolean | null
}

export interface JourneyDetails {
	passengers?: Passenger[]
	segments?: JourneySegment[]
	/** Train/bus only: the agency or site the ticket was bought through. */
	retailer?: string | null
}

export interface CarDetails {
	supplier?: string | null
	rentalCompany?: string | null
	carType?: string | null
	carFeatures?: string[]
	driver?: { name?: string | null }
	pickup?: WhenWhere
	dropoff?: WhenWhere
}

export interface HotelDetails {
	propertyName?: string | null
	address?: string | null
	checkIn?: WhenWhere
	checkOut?: WhenWhere
	roomType?: string | null
	board?: string | null
	numberOfRooms?: number | null
	guests?: { name?: string | null }[]
}

export type BookingDetails = JourneyDetails & CarDetails & HotelDetails & Record<string, unknown>

/** The user's decision about a booking, orthogonal to its provider-side status. */
export type ReviewState = 'draft' | 'confirmed' | 'discarded' | 'archived'

/** What every form of a booking carries. */
export interface BookingBase {
	id: number
	tripId: number | null
	type: string
	provider: string | null
	bookingReference: string | null
	confirmationNumber: string | null
	title: string | null
	/** What the provider did: active, cancelled or superseded. */
	status: string
	/** What the user decided: draft, confirmed, discarded or archived. */
	reviewState: ReviewState
	confidence: number | null
	/** RFC Message-ID of the email that created this booking — the trail back to it. */
	sourceMessageId: string | null
	/**
	 * The group of maybe-the-same bookings this one belongs to, or null. A group
	 * rather than a pointer at one other booking: three emails about one booking
	 * is ordinary, and every member has to see every other.
	 */
	duplicateGroupId: number | null
	startDate: string | null
	endDate: string | null
	createdAt: string | null
	updatedAt: string | null
	confirmedAt: string | null
}

/** A booking in full, with its type-specific details. */
export interface Booking extends BookingBase {
	details: BookingDetails
}

/** A booking as a list row: no details. */
export interface BookingSummary extends BookingBase {
	/** Another booking that is neither discarded nor archived may be the same one. */
	hasPossibleDuplicate: boolean
	/** It is neither discarded nor archived, and a later email's update waits for a decision. */
	hasPendingUpdate: boolean
}

/** A booking as the calendar draws it: its legs are in the details. */
export interface CalendarBooking extends BookingSummary {
	details: BookingDetails
}

/** One page of a list the server filters and sorts. */
export interface Page<T> {
	items: T[]
	/** How many rows match the filter, on every page together. */
	total: number
	offset: number
	limit: number
}

/** What became of an update a later email proposed for a booking. */
export type UpdateState = 'pending' | 'applied' | 'rejected'

/** One PDF attachment of an email, as recorded when the email was read. */
export interface MessageAttachment {
	filename: string | null
	/** Null when the file was never opened. */
	pages: number | null
	pagesRead: number | null
	/** Bytes of text sent to the model. */
	chars: number | null
	/** read / no_text / encrypted / failed / crashed / too_large / too_many / disabled */
	outcome: string
	/** Only part of the file was read: the page cap, or the text cap. */
	truncated: boolean
}

/**
 * One row of the ingestion ledger, an email that was read from the mailbox, as a
 * list shows it.
 */
export interface MessageSummary {
	id: number
	mailbox: string
	messageId: string
	subject: string | null
	/** Display form of the From header; null on messages ingested before it was captured. */
	sender: string | null
	status: string
	failureKind: string | null
	/** ExtractionIssue reason slugs from the last attempt, e.g. 'repaired_json'. */
	issueReasons: string[]
	/**
	 * Bookings this email is about but did not create, because they already
	 * existed. Possible duplicates are *not* here — those are a booking-to-booking
	 * relation.
	 */
	relatedBookingIds: number[]
	error: string | null
	/** Whether the model's response is kept; it comes with the full message. */
	hasResponse: boolean
	attempts: number
	/** False once the retained body has been dropped — no re-extraction possible. */
	canRetry: boolean
	/**
	 * The user discarded this row, so it no longer asks for attention — the same
	 * word a booking uses, meaning the same thing. Orthogonal to `status`, which
	 * keeps saying what the pipeline observed. Cleared by a retry.
	 */
	discarded: boolean
	/**
	 * Every PDF attachment found when the email was read, and what became of it.
	 * Empty for an email without PDFs, and for rows read before attachments were.
	 */
	attachments: MessageAttachment[]
	sentAt: string | null
	processedAt: string | null
	/** What became of what an email about a booking you have proposed; null without an update. */
	updateState: UpdateState | null
	/** There is something to restore: the discarded flag, or an update the user rejected. */
	canRestore: boolean
}

/** A message in full. */
export interface Message extends Omit<MessageSummary, 'hasResponse' | 'updateState' | 'canRestore'> {
	/** Raw model output from the last attempt (truncated server-side). */
	lastResponse: string | null
}

/** One change an update makes. */
export interface UpdateChange {
	/** field / cancel_booking / cancel_leg / add_passenger / replace_legs / add_leg */
	kind: string
	/** A header field, or a dot-separated place in the details: `segments.0.seat`. */
	path: string
	before: unknown
	after: unknown
	/** Set on a change that is shown but not made: when the newer email that decided it was sent. */
	replacedAt?: string
}

/** What a later email says about a booking, and what became of it. */
export interface BookingUpdate {
	id: number
	bookingId: number
	state: UpdateState
	/** Why a rejected one closed itself, 'replaced' or 'nothing_new'; null when the user rejected it. */
	reason: string | null
	sentAt: string | null
	decidedAt: string | null
	/** The email, unless it is gone. */
	message: { id: number, subject: string | null } | null
	canUndo: boolean
	/** Only while pending, and only with the booking. The token goes back with Apply. */
	plan: { changes: UpdateChange[], replaced: UpdateChange[], token: string } | null
}

/** What a trip is for. Open to growth — see Trip::TYPES server-side. */
export type TripType = 'work' | 'leisure'

export interface Trip {
	id: number
	name: string
	/** null until the user classifies it; never guessed from the bookings. */
	type: TripType | null
	/** '#rrggbb', exactly as CSS and NcColorPicker use it, or null. */
	color: string | null
	startDate: string | null
	endDate: string | null
	notes: string | null
}

/** A trip with what its linked bookings add up to. */
export interface TripSummary extends Trip {
	/** Earliest start among the bookings, YYYY-MM-DD, or null when none is dated. */
	spanStart: string | null
	spanEnd: string | null
	/** Distinct types, sorted. */
	bookingTypes: string[]
	bookingCount: number
}

/** A booking with everything its panel links to. */
export interface BookingDetail {
	booking: Booking
	sourceMessage: MessageSummary | null
	/** Other live bookings it may be the same as. */
	duplicates: BookingSummary[]
	trip: TripSummary | null
	/** Those to decide on, oldest first, then the decided ones, newest first. */
	updates: BookingUpdate[]
}

/** A trip with its bookings in travel order. */
export interface TripDetail {
	trip: TripSummary
	bookings: BookingSummary[]
}

/** A message with everything its panel and its expanded row need. */
export interface MessageDetail {
	message: Message
	createdBookings: BookingSummary[]
	/** Bookings it is about but did not create. */
	relatedBookings: BookingSummary[]
	/** Live bookings that those it created may be the same as. */
	duplicates: BookingSummary[]
	/** What it proposed for bookings the user has, without the plans. */
	updates: BookingUpdate[]
}

/** The counts the client cannot make, since it holds only the loaded pages. */
export interface Summary {
	/** Drafts, possible duplicates and bookings with an update to decide on, each once. */
	bookingsToReview: number
	messagesNeedingAttention: number
	bookingTypes: string[]
	messages: number
	bookings: number
}

const unwrap = <T>(data: { ocs: { data: T } }): T => data.ocs.data

export const fetchSummary = async (): Promise<Summary> => {
	const res = await axios.get(base('summary'))
	return unwrap(res.data)
}

/** Which bookings, in what order. See `GET /api/bookings` for the values. */
export interface BookingListParams {
	filter?: string
	type?: string
	/** A trip id, 'none', or 'link:<id>' for what the link dialog offers. */
	trip?: string
	sort: string
	direction: string
	/** The viewer's local date: the server must not guess a timezone. */
	today: string
}

export const listBookings = async (
	params: BookingListParams,
	range: { offset: number, limit: number },
): Promise<Page<BookingSummary>> => {
	const res = await axios.get(base('bookings'), { params: { ...params, ...range } })
	return unwrap(res.data)
}

/**
 * The bookings overlapping a range of days, with their details.
 * @param range the range
 * @param range.from first day, YYYY-MM-DD
 * @param range.to last day, inclusive
 * @param range.showAll whether to include discarded and archived bookings
 */
export const listCalendarBookings = async (
	{ from, to, showAll }: { from: string, to: string, showAll: boolean },
): Promise<Page<CalendarBooking>> => {
	const res = await axios.get(base('bookings'), {
		params: { from, to, details: 1, filter: showAll ? 'all' : 'visible' },
	})
	return unwrap(res.data)
}

export const fetchBooking = async (id: number): Promise<BookingDetail> => {
	const res = await axios.get(base(`bookings/${id}`))
	return unwrap(res.data)
}

export const updateBooking = async (id: number, fields: Partial<Pick<Booking, 'title' | 'provider' | 'bookingReference' | 'confirmationNumber'>>): Promise<Booking> => {
	const res = await axios.put(base(`bookings/${id}`), fields)
	return unwrap(res.data)
}

/**
 * Confirm / discard / archive / un-discard. Soft — see deleteBooking to purge.
 * @param id the booking to move
 * @param reviewState the target review state
 */
export const setBookingReviewState = async (id: number, reviewState: ReviewState): Promise<Booking> => {
	const res = await axios.post(base(`bookings/${id}/review`), { reviewState })
	return unwrap(res.data)
}

/**
 * Say one booking is not the same as the others it is grouped with. The rest of
 * the group stays grouped. Not undoable — only re-running the source email
 * brings the flag back.
 * @param id the booking to take out of the group
 */
export const leaveDuplicateGroup = async (id: number): Promise<Booking> => {
	const res = await axios.delete(base(`bookings/${id}/duplicate`))
	return unwrap(res.data)
}

/**
 * Make the changes an update proposes. Refused with a sentence for the user when
 * they are no longer the ones shown.
 * @param id the update
 * @param token the token of the plan that was shown
 */
export const applyUpdate = async (id: number, token: string): Promise<void> => {
	await axios.post(base(`updates/${id}/apply`), { token })
}

export const rejectUpdate = async (id: number): Promise<void> => {
	await axios.post(base(`updates/${id}/reject`))
}

/**
 * Put back what the booking's latest applied update changed; it then waits again.
 * @param id the update
 */
export const undoUpdate = async (id: number): Promise<void> => {
	await axios.post(base(`updates/${id}/undo`))
}

/**
 * Permanent removal, leaving no tombstone.
 * @param id the booking to delete
 */
export const deleteBooking = async (id: number): Promise<void> => {
	await axios.delete(base(`bookings/${id}`))
}

export const assignBookingToTrip = async (id: number, tripId: number | null): Promise<Booking> => {
	const res = await axios.post(base(`bookings/${id}/trip`), { tripId })
	return unwrap(res.data)
}

/** Which messages, in what order. See `GET /api/messages` for the values. */
export interface MessageListParams {
	filter: string
	sort: string
	direction: string
}

export const listMessages = async (
	params: MessageListParams,
	range: { offset: number, limit: number },
): Promise<Page<MessageSummary>> => {
	const res = await axios.get(base('messages'), { params: { ...params, ...range } })
	return unwrap(res.data)
}

export const fetchMessage = async (id: number): Promise<MessageDetail> => {
	const res = await axios.get(base(`messages/${id}`))
	return unwrap(res.data)
}

/**
 * Fetch the retained email body for one message. Kept out of the list response
 * because it is the bulky column — only the row the user opened needs it.
 * @param id the message whose body to read
 */
export const fetchMessageBody = async (id: number): Promise<string | null> => {
	const res = await axios.get(base(`messages/${id}/body`))
	return unwrap<{ id: number, bodyText: string | null }>(res.data).bodyText
}

/**
 * Re-run the extraction for an already-ingested message. Asynchronous: the
 * model answers later, so the row updates on a subsequent reload.
 * @param id the message to re-extract
 */
export const retryMessage = async (id: number): Promise<Message> => {
	const res = await axios.post(base(`messages/${id}/retry`), {})
	return unwrap(res.data)
}

/**
 * Discard a ledger row, or restore it — for the failures a retry cannot fix.
 * The row itself is kept either way: it is the dedup key, so deleting it would
 * only have the next mailbox read ingest the same email again.
 * @param id the message to discard
 * @param discarded true to discard, false to have it count again
 */
export const discardMessage = async (id: number, discarded: boolean): Promise<Message> => {
	const url = base(`messages/${id}/discard`)
	const res = discarded ? await axios.post(url, {}) : await axios.delete(url)
	return unwrap(res.data)
}

export const listTrips = async (): Promise<TripSummary[]> => {
	const res = await axios.get(base('trips'))
	return unwrap(res.data)
}

export const fetchTrip = async (id: number): Promise<TripDetail> => {
	const res = await axios.get(base(`trips/${id}`))
	return unwrap(res.data)
}

/**
 * Fields a trip's editor can set. Type and colour accept '' to clear them —
 * undefined means "leave alone", which is a different request.
 * @see updateTrip
 */
export interface TripFields {
	name?: string
	notes?: string | null
	type?: TripType | ''
	color?: string | ''
}

export const createTrip = async (name: string, fields: Omit<TripFields, 'name'> = {}): Promise<Trip> => {
	const res = await axios.post(base('trips'), { name, ...fields })
	return unwrap(res.data)
}

export const updateTrip = async (id: number, fields: TripFields): Promise<Trip> => {
	const res = await axios.put(base(`trips/${id}`), fields)
	return unwrap(res.data)
}

export const deleteTrip = async (id: number): Promise<void> => {
	await axios.delete(base(`trips/${id}`))
}

export interface UserSettings {
	enabled: boolean
	imapHost: string
	imapPort: number
	imapSecurity: string
	imapUser: string
	mailbox: string
	intervalMinutes: number
	hasPassword: boolean
	isConfigured: boolean
	/** When the mailbox was last read, ISO 8601; null when never. */
	lastReadAt: string | null
	/** Messages in the mailbox still to be looked at. */
	backlog: number
}

export const fetchSettings = async (): Promise<UserSettings> => {
	const res = await axios.get(base('settings'))
	return unwrap(res.data)
}

export const saveSettings = async (settings: Partial<UserSettings> & { imapPassword?: string }): Promise<UserSettings> => {
	const res = await axios.put(base('settings'), settings)
	return unwrap(res.data)
}

export const testConnection = async (): Promise<{ ok: boolean, error?: string }> => {
	const res = await axios.post(base('settings/test'), {})
	return unwrap(res.data)
}

/**
 * The model an extraction is currently sent to. Read-only diagnostics, handed
 * to the settings panels as initial state rather than fetched: it is a property
 * of the instance's configuration, not of anything the page can change.
 *
 * Note this describes what the NEXT extraction will use — Task Processing keeps
 * no record of the provider or model a completed task ran on, so it cannot be
 * read back per booking.
 */
export interface LlmProviderInfo {
	taskTypeId: string
	providerId: string
	providerName: string
	model: string | null
	maxTokens: number | null
	expectedRuntime: number
	/** Null for a local provider, an unrecognised one, or a non-admin viewer. */
	endpointUrl: string | null
}

/** Everything the settings panels are handed about extraction's LLM side. */
export interface LlmDiagnostics {
	provider: LlmProviderInfo | null
	/** Whether this viewer may see the endpoint URL (admins only). */
	canSeeEndpoint: boolean
	/** The rules + schema sent ahead of each email. */
	promptTemplate: string
	/** Whether the text of PDF attachments is sent with the email. */
	pdfAttachments: boolean
}

export interface AdminSettings {
	enabled: boolean
	/** How many of the newest messages one mailbox read looks at, per user. */
	fetchPerRun: number
	/** Most extractions waiting on the model at once, instance-wide; at least 1. */
	maxInFlight: number
	/** Most extractions started per rolling hour, instance-wide; 0 means no limit. */
	maxPerHour: number
	/** Whether the text of PDF attachments is sent to the model with the email. */
	pdfAttachments: boolean
	/** Whether IMAP server certificates are verified; on unless an admin opts out. */
	verifyImapCertificates: boolean
}

export const saveAdminSettings = async (settings: Partial<AdminSettings>): Promise<AdminSettings> => {
	const res = await axios.put(base('admin/settings'), settings)
	return unwrap(res.data)
}

/* ---------------------------------------------------------- backup & restore */

export interface BackupCounts {
	trips: number
	bookings: number
	messages: number
	/** Follow-up emails' updates, which go with their booking. */
	updates: number
}

/** One row of a backup that was not written, and the row it gave way to, if any. */
export interface BackupSkip {
	kind: 'trip' | 'booking' | 'message'
	reason: 'trip_exists' | 'booking_exists' | 'message_exists' | 'unfinished_no_text'
	label: string
	existingId: number | null
}

/** What importing a file would do (a preview) or did (an import): one shape for both. */
export interface BackupReport {
	appVersion: string
	/** When the file was made: the server's UTC clock, with no offset written. */
	exportedAt: string
	includesEmailText: boolean
	inFile: BackupCounts
	/** What the user had beforehand, and so what "replace" deletes. */
	existing: BackupCounts
	imported: BackupCounts
	/** How many of the imported emails go to the model, having never been answered. */
	requeued: number
	skipped: BackupSkip[]
}

export const exportBackup = async (includeEmailText: boolean): Promise<Blob> => {
	const res = await axios.get(base('backup/export'), {
		params: { includeEmailText: includeEmailText ? 1 : 0 },
		responseType: 'blob',
	})
	return res.data
}

const backupForm = (file: File, replace: boolean): FormData => {
	const form = new FormData()
	form.append('backup', file)
	form.append('replace', replace ? '1' : '0')
	return form
}

/**
 * Validate a file and report what importing it would do. Writes nothing.
 * @param file the backup
 * @param replace whether the import would delete the existing data first
 */
export const previewBackup = async (file: File, replace: boolean): Promise<BackupReport> => {
	const res = await axios.post(base('backup/preview'), backupForm(file, replace))
	return unwrap(res.data)
}

/**
 * Restore a file. Asks for no password: the preview is the confirmation.
 * @param file the backup
 * @param replace whether to delete the existing data first
 */
export const importBackup = async (file: File, replace: boolean): Promise<BackupReport> => {
	const res = await axios.post(base('backup/import'), backupForm(file, replace))
	return unwrap(res.data)
}

/* -------------------------------------------------- developer / debug tools */

export interface LogEntry {
	id: number
	level: string
	step: string
	message: string
	context: string | null
	createdAt: string | null
}

export const runIngestNow = async (): Promise<{ enqueued: number }> => {
	const res = await axios.post(base('dev/ingest'), {})
	return unwrap(res.data)
}

export const fetchLogs = async (): Promise<LogEntry[]> => {
	const res = await axios.get(base('dev/logs'))
	return unwrap(res.data)
}

export const clearLogs = async (): Promise<void> => {
	await axios.delete(base('dev/logs'))
}

export const wipeData = async (): Promise<void> => {
	await axios.delete(base('dev/data'))
}
