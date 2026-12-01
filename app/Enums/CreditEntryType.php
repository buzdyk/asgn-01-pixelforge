<?php

namespace App\Enums;

/**
 * The type of a credit entry (ADR 0011). The check constraint of credit_entries lists the same values.
 */
enum CreditEntryType: string
{
    case Purchase = 'purchase';
    case Hold = 'hold';
    case Release = 'release';
    case Charge = 'charge';
}
