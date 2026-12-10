<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Transaction\Enum;

/**
 * The exact call or check boundary at which the first Throwable of one bound matched mutation was proven to
 * occur. Added in 1.2.0, absent from 1.1.0. A site is null in the evidence when it could not be proven.
 *
 * Every site names a real boundary, never a guess from the coarse failure stage. The stage of the settlement
 * (for example Begin, Commit or Rollback for TransactionControl, and the original stage of a confirmation probe)
 * stays in the settlement.
 */
enum MatchedMutationFailureSiteEnum: string
{
    /** Library validation of the ownership, identity or assignments. */
    case AdmissionValidation = 'ADMISSION_VALIDATION';

    /** The PDO is not the owner's object, or the owner's lease could not be taken. */
    case AdmissionAuthority = 'ADMISSION_AUTHORITY';

    /** A PDO attribute read of the driver-eligibility check threw. */
    case AdmissionDriverAttribute = 'ADMISSION_DRIVER_ATTRIBUTE';

    /** The connection or the session settings are ineligible, or a state changed during admission. */
    case AdmissionEligibility = 'ADMISSION_ELIGIBILITY';

    /** The memory-only authority gate refused a driver interaction. */
    case AuthorityGate = 'AUTHORITY_GATE';

    case SessionProbeQuery = 'SESSION_PROBE_QUERY';
    case SessionProbeFetch = 'SESSION_PROBE_FETCH';
    case SessionProbeErrorCode = 'SESSION_PROBE_ERROR_CODE';
    case SessionProbeCursorRelease = 'SESSION_PROBE_CURSOR_RELEASE';
    case SessionProbeValidation = 'SESSION_PROBE_VALIDATION';
    case SessionProbeAttribute = 'SESSION_PROBE_ATTRIBUTE';
    case SessionProbeActivity = 'SESSION_PROBE_ACTIVITY';

    case TargetReadPrepare = 'TARGET_READ_PREPARE';
    case TargetReadBind = 'TARGET_READ_BIND';
    case TargetReadExecute = 'TARGET_READ_EXECUTE';
    case TargetReadFetch = 'TARGET_READ_FETCH';
    case TargetReadErrorCode = 'TARGET_READ_ERROR_CODE';
    case TargetReadAttribute = 'TARGET_READ_ATTRIBUTE';
    case TargetReadCursorRelease = 'TARGET_READ_CURSOR_RELEASE';
    case TargetReadValidation = 'TARGET_READ_VALIDATION';

    case TargetUpdatePrepare = 'TARGET_UPDATE_PREPARE';
    case TargetUpdateBind = 'TARGET_UPDATE_BIND';

    /** The actual PDO error-mode read made immediately before the intended UPDATE execute. It is not an execute failure. */
    case TargetUpdateErrorMode = 'TARGET_UPDATE_ERROR_MODE';
    case TargetUpdateExecute = 'TARGET_UPDATE_EXECUTE';
    case TargetUpdateRowCount = 'TARGET_UPDATE_ROW_COUNT';
    case TargetUpdateCursorRelease = 'TARGET_UPDATE_CURSOR_RELEASE';

    case DiagnosticPrepare = 'DIAGNOSTIC_PREPARE';
    case DiagnosticExecute = 'DIAGNOSTIC_EXECUTE';
    case DiagnosticFetch = 'DIAGNOSTIC_FETCH';
    case DiagnosticErrorCode = 'DIAGNOSTIC_ERROR_CODE';
    case DiagnosticCursorRelease = 'DIAGNOSTIC_CURSOR_RELEASE';
    case DiagnosticValidation = 'DIAGNOSTIC_VALIDATION';

    /** Transaction control SQL. The settlement stage tells Begin, Commit and Rollback apart. */
    case TransactionControl = 'TRANSACTION_CONTROL';

    /** A detected continuity or state mismatch in a confirmation. */
    case Confirmation = 'CONFIRMATION';

    /** The terminal handoff of the attempt's own lease or the unconfirmed settlement it found. */
    case TerminalHandoff = 'TERMINAL_HANDOFF';
}
