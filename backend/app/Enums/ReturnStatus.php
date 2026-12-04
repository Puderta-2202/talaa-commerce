<?php

namespace App\Enums;

enum ReturnStatus: string
{
    case REQUESTED = 'requested';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';
    case AWAITING_SHIPMENT = 'awaiting_shipment';
    case RETURN_SHIPPED = 'return_shipped';
    case RETURN_RECEIVED = 'return_received';
    case INSPECTING = 'inspecting';
    case ACCEPTED = 'accepted';
    case PARTIALLY_ACCEPTED = 'partially_accepted';
    case COMPLETED = 'completed';
    case CANCELLED = 'cancelled';
}
