<?php

namespace App\Enums;

enum DisputeStatus: string
{
    case OPEN = 'open';
    case UNDER_REVIEW = 'under_review';
    case AWAITING_CUSTOMER = 'awaiting_customer';
    case AWAITING_VENDOR = 'awaiting_vendor';
    case RESOLVED = 'resolved';
    case REJECTED = 'rejected';
    case CLOSED = 'closed';
}
