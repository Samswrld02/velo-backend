<?php

namespace App\Enums;

enum TicketType: string
{
    case Incident = 'incident';
    case Question = 'question';
    case Task = 'task';
    case Change = 'change';
}
