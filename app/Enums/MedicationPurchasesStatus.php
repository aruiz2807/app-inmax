<?php

namespace App\Enums;

enum MedicationPurchasesStatus: string
{
    case Requested = 'requested';
    case InProgress = 'in_progress';
    case Received = 'received';
    case Partial = 'partial';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match($this) {
            self::Requested => 'Solicitado',
            self::InProgress => 'Por recibir',
            self::Received => 'Recibido',
            self::Partial => 'Parcial',
            self::Closed => 'Cerrado',
            self::Cancelled => 'Cancelada',
        };
    }
}
