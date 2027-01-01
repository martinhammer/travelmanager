<?php

declare(strict_types=1);

namespace OCA\TravelManager;

/**
 * Shared response shapes for the OpenAPI spec / typed clients.
 *
 * @psalm-type TravelManagerBooking = array{
 *     id: int,
 *     tripId: int|null,
 *     type: string,
 *     provider: string|null,
 *     bookingReference: string|null,
 *     confirmationNumber: string|null,
 *     title: string|null,
 *     status: string,
 *     reviewState: string,
 *     confidence: float|null,
 *     sourceMessageId: string|null,
 *     duplicateGroupId: int|null,
 *     details: array<string, mixed>,
 *     startDate: string|null,
 *     endDate: string|null,
 *     createdAt: string|null,
 *     updatedAt: string|null,
 *     confirmedAt: string|null,
 * }
 *
 * A booking as a list shows it. `details` is present only on rows asked for by
 * date range with details=1.
 *
 * @psalm-type TravelManagerBookingSummary = array{
 *     id: int,
 *     tripId: int|null,
 *     type: string,
 *     provider: string|null,
 *     bookingReference: string|null,
 *     confirmationNumber: string|null,
 *     title: string|null,
 *     status: string,
 *     reviewState: string,
 *     confidence: float|null,
 *     sourceMessageId: string|null,
 *     duplicateGroupId: int|null,
 *     details?: array<string, mixed>,
 *     startDate: string|null,
 *     endDate: string|null,
 *     createdAt: string|null,
 *     updatedAt: string|null,
 *     confirmedAt: string|null,
 *     hasPossibleDuplicate: bool,
 *     hasPendingUpdate: bool,
 * }
 *
 * @psalm-type TravelManagerBookingList = array{
 *     items: list<TravelManagerBookingSummary>,
 *     total: int,
 *     offset: int,
 *     limit: int,
 * }
 *
 * One PDF attachment of an email and what became of it at ingestion. `outcome`
 * is read / no_text / encrypted / failed / crashed / too_large / too_many /
 * disabled; the counts are null when the file was never opened.
 *
 * @psalm-type TravelManagerAttachment = array{
 *     filename: string|null,
 *     pages: int|null,
 *     pagesRead: int|null,
 *     chars: int|null,
 *     outcome: string,
 *     truncated: bool,
 * }
 *
 * @psalm-type TravelManagerMessage = array{
 *     id: int,
 *     mailbox: string,
 *     messageId: string,
 *     subject: string|null,
 *     sender: string|null,
 *     status: string,
 *     failureKind: string|null,
 *     issueReasons: list<string>,
 *     relatedBookingIds: list<int>,
 *     error: string|null,
 *     lastResponse: string|null,
 *     attempts: int,
 *     canRetry: bool,
 *     discarded: bool,
 *     attachments: list<TravelManagerAttachment>,
 *     sentAt: string|null,
 *     processedAt: string|null,
 * }
 *
 * A message as a list shows it: no model response, only whether there is one.
 *
 * @psalm-type TravelManagerMessageSummary = array{
 *     id: int,
 *     mailbox: string,
 *     messageId: string,
 *     subject: string|null,
 *     sender: string|null,
 *     status: string,
 *     failureKind: string|null,
 *     issueReasons: list<string>,
 *     relatedBookingIds: list<int>,
 *     error: string|null,
 *     hasResponse: bool,
 *     attempts: int,
 *     canRetry: bool,
 *     discarded: bool,
 *     attachments: list<TravelManagerAttachment>,
 *     sentAt: string|null,
 *     processedAt: string|null,
 *     updateState: string|null,
 *     canRestore: bool,
 * }
 *
 * @psalm-type TravelManagerMessageList = array{
 *     items: list<TravelManagerMessageSummary>,
 *     total: int,
 *     offset: int,
 *     limit: int,
 * }
 *
 * One change an update makes, or with `replacedAt` one that a newer email decided
 * and that is only shown. `path` is a header field or a dot-separated place in the
 * booking's details; the values are as they are stored.
 *
 * @psalm-type TravelManagerUpdateChange = array{
 *     kind: string,
 *     path: string,
 *     before: mixed,
 *     after: mixed,
 *     replacedAt?: string,
 * }
 *
 * The token goes back when the update is applied, so that what is applied is what
 * was shown.
 *
 * @psalm-type TravelManagerUpdatePlan = array{
 *     changes: list<TravelManagerUpdateChange>,
 *     replaced: list<TravelManagerUpdateChange>,
 *     token: string,
 * }
 *
 * What a later email says about a booking. `state` is pending, applied or
 * rejected; `reason` is set on one that closed itself: replaced or nothing_new.
 * The plan is there only while pending, and only with the booking.
 *
 * @psalm-type TravelManagerBookingUpdate = array{
 *     id: int,
 *     bookingId: int,
 *     state: string,
 *     reason: string|null,
 *     sentAt: string|null,
 *     decidedAt: string|null,
 *     message: array{id: int, subject: string|null}|null,
 *     canUndo: bool,
 *     plan: TravelManagerUpdatePlan|null,
 * }
 *
 * One message in full with the bookings it is connected to: those it created,
 * those it is about but did not create, and those its own may be the same as.
 *
 * @psalm-type TravelManagerMessageDetail = array{
 *     message: TravelManagerMessage,
 *     createdBookings: list<TravelManagerBookingSummary>,
 *     relatedBookings: list<TravelManagerBookingSummary>,
 *     duplicates: list<TravelManagerBookingSummary>,
 *     updates: list<TravelManagerBookingUpdate>,
 * }
 *
 * The retained email body, up to 20000 characters, fetched on its own.
 *
 * @psalm-type TravelManagerMessageBody = array{
 *     id: int,
 *     bodyText: string|null,
 * }
 *
 * @psalm-type TravelManagerTrip = array{
 *     id: int,
 *     name: string,
 *     type: string|null,
 *     color: string|null,
 *     startDate: string|null,
 *     endDate: string|null,
 *     notes: string|null,
 *     createdAt: string|null,
 *     updatedAt: string|null,
 * }
 *
 * A trip with what its linked bookings add up to.
 *
 * @psalm-type TravelManagerTripSummary = array{
 *     id: int,
 *     name: string,
 *     type: string|null,
 *     color: string|null,
 *     startDate: string|null,
 *     endDate: string|null,
 *     notes: string|null,
 *     createdAt: string|null,
 *     updatedAt: string|null,
 *     spanStart: string|null,
 *     spanEnd: string|null,
 *     bookingTypes: list<string>,
 *     bookingCount: int,
 * }
 *
 * @psalm-type TravelManagerTripDetail = array{
 *     trip: TravelManagerTripSummary,
 *     bookings: list<TravelManagerBookingSummary>,
 * }
 *
 * @psalm-type TravelManagerBookingDetail = array{
 *     booking: TravelManagerBooking,
 *     sourceMessage: TravelManagerMessageSummary|null,
 *     duplicates: list<TravelManagerBookingSummary>,
 *     trip: TravelManagerTripSummary|null,
 *     updates: list<TravelManagerBookingUpdate>,
 * }
 *
 * @psalm-type TravelManagerSummary = array{
 *     bookingsToReview: int,
 *     messagesNeedingAttention: int,
 *     bookingTypes: list<string>,
 *     messages: int,
 *     bookings: int,
 * }
 *
 * @psalm-type TravelManagerUserSettings = array{
 *     enabled: bool,
 *     imapHost: string,
 *     imapPort: int,
 *     imapSecurity: string,
 *     imapUser: string,
 *     mailbox: string,
 *     intervalMinutes: int,
 *     hasPassword: bool,
 *     isConfigured: bool,
 *     lastReadAt: string|null,
 *     backlog: int,
 * }
 *
 * @psalm-type TravelManagerAdminSettings = array{
 *     enabled: bool,
 *     fetchPerRun: int,
 *     maxInFlight: int,
 *     maxPerHour: int,
 *     pdfAttachments: bool,
 *     verifyImapCertificates: bool,
 * }
 *
 * @psalm-type TravelManagerConnectionTest = array{
 *     ok: bool,
 *     error: string,
 * }
 *
 * @psalm-type TravelManagerLog = array{
 *     id: int,
 *     level: string,
 *     step: string,
 *     message: string,
 *     context: string|null,
 *     createdAt: string|null,
 * }
 *
 * @psalm-type TravelManagerBackupCounts = array{
 *     trips: int,
 *     bookings: int,
 *     messages: int,
 *     updates: int,
 * }
 *
 * @psalm-type TravelManagerBackupSkip = array{
 *     kind: string,
 *     reason: string,
 *     label: string,
 *     existingId: int|null,
 * }
 *
 * @psalm-type TravelManagerBackupReport = array{
 *     appVersion: string,
 *     exportedAt: string,
 *     includesEmailText: bool,
 *     inFile: TravelManagerBackupCounts,
 *     existing: TravelManagerBackupCounts,
 *     imported: TravelManagerBackupCounts,
 *     requeued: int,
 *     skipped: list<TravelManagerBackupSkip>,
 * }
 *
 * @psalm-suppress UnusedClass
 */
class ResponseDefinitions {
}
