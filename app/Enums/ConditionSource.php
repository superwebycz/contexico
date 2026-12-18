<?php

namespace App\Enums;

enum ConditionSource: string
{
    case Filename = 'filename';
    case Text = 'text';
    case Sender = 'sender';
    case Subject = 'subject';
    case MailAccount = 'mail_account';
}
