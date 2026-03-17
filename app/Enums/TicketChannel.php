<?php

namespace App\Enums;

enum TicketChannel: string
{
    case Email = 'email';
    case Portal = 'portal';
    case Api = 'api';
    case Phone = 'phone';
    case Chat = 'chat';
}
