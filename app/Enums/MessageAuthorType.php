<?php

namespace App\Enums;

enum MessageAuthorType: string
{
    case Agent = 'agent';
    case Contact = 'contact';
    case System = 'system';
}
