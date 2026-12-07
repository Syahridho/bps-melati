<?php

namespace App\Enums;

enum SocialConnectionStatus: string
{
    case Connected = 'connected';
    case NeedsReauth = 'needs_reauth';
    case Disconnected = 'disconnected';
}
