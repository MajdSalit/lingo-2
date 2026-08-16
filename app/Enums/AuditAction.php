<?php

namespace App\Enums;

/**
 * The fixed set of audited intents — one case per sensitive operation this API owns,
 * grouped by the service that writes it. A test asserts this list against the code, so an
 * operation added later without an audit call fails rather than going unrecorded.
 *
 * Intents, not table events: RECORD_TRANSACTION and REVERSE_TRANSACTION both insert one
 * main_treasury_logs row, which is exactly why a model observer could not tell them apart
 * and why AuditLogger is called explicitly.
 */
enum AuditAction: string
{
    // TreasuryService
    case RECORD_TRANSACTION = 'record_transaction';
    case REVERSE_TRANSACTION = 'reverse_transaction';
    case ADJUST_TRANSACTION = 'adjust_transaction';
    case CLOSE_TREASURY = 'close_treasury';

    // StudentFinanceService
    case RECORD_PAYMENT = 'record_payment';
    case ADJUST_STUDENT = 'adjust_student';
    case WITHDRAW_STUDENT = 'withdraw_student';
    case PAY_FINE = 'pay_fine';

    // AccountantPayrollService
    case PAYOUT_INSTRUCTOR = 'payout_instructor';
    case ACTION_ADVANCE = 'action_advance';
    case SUBMIT_PAYROLL = 'submit_payroll';
    case APPROVE_PAYROLL = 'approve_payroll';
    case REJECT_PAYROLL = 'reject_payroll';
    case PAY_PAYROLL_RECORD = 'pay_payroll_record';

    // InventoryService
    case ADJUST_INVENTORY = 'adjust_inventory';
    case APPLY_RECONCILIATION = 'apply_reconciliation';
    case CLAIM_DELIVERABLE = 'claim_deliverable';
    case DISPENSE_INVENTORY = 'dispense_inventory';

    // ShipmentService
    case UPDATE_SHIPMENT_STATUS = 'update_shipment_status';
    case CONFIRM_SHIPMENT_RECEIPT = 'confirm_shipment_receipt';

    // RegistrationReceiptService
    case COLLECT_RECEIPT = 'collect_receipt';

    // StaffFeedService
    case CREATE_TASK = 'create_task';
    case SEND_NOTIFICATION = 'send_notification';

    // UserService
    case CREATE_USER = 'create_user';

    // CourseBatchService
    case CREATE_BATCH = 'create_batch';

    // SystemBackupService
    case CREATE_BACKUP = 'create_backup';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
