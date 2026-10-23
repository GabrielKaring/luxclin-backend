<?php

declare(strict_types=1);

namespace App\Enums;

enum AuthActivity: string
{
    case LoginFailed = 'login.failed';

    case LoginWaitOpened = 'login.wait_opened';

    case LoginLocked = 'login.locked';

    case PasswordChanged = 'password.changed';

    case InviteResent = 'invite.resent';
}
