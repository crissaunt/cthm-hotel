<?php

namespace App\Support\Folio;

/**
 * Ways a guest can pay at this hotel. Rows recorded earlier with other modes (UPI, QRIS and so on) keep them.
 */
final class PaymentModes
{
    public const ALL = ['Cash', 'Card', 'GCash', 'Maya', 'Bank Transfer', 'Company Credit', 'OTA Prepaid', 'Cheque', 'Other'];

    /** Modes where the money moves outside the till, so a reference number is needed to trace it. */
    public const NEEDS_REFERENCE = ['Card', 'GCash', 'Maya', 'Bank Transfer', 'Cheque', 'OTA Prepaid'];
}
