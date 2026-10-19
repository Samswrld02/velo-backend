<?php

namespace App\Enums;

enum ErrorCode: string
{
    // Infrastructure
    case ValidationError = 'VALIDATION_ERROR';
    case ResourceNotFound = 'RESOURCE_NOT_FOUND';
    case Forbidden = 'FORBIDDEN';
    case ServerError = 'SERVER_ERROR';

    // Authentication
    case InvalidCredentials = 'INVALID_CREDENTIALS';
    case AccountDeactivated = 'ACCOUNT_DEACTIVATED';
    case RateLimitExceeded = 'RATE_LIMIT_EXCEEDED';
    case InvalidPasswordResetToken = 'INVALID_PASSWORD_RESET_TOKEN';
    case PasswordResetThrottled = 'PASSWORD_RESET_THROTTLED';

    // Organization / Tenancy
    case OrgHeaderRequired = 'ORG_HEADER_REQUIRED';
    case OrgMembershipRequired = 'ORG_MEMBERSHIP_REQUIRED';
    case AdminRequired = 'ADMIN_REQUIRED';

    // Webhook
    case WebhookSignatureMissing = 'WEBHOOK_SIGNATURE_MISSING';
    case WebhookSignatureInvalid = 'WEBHOOK_SIGNATURE_INVALID';

    // Discord bot
    case BotTokenMissing = 'BOT_TOKEN_MISSING';
    case BotTokenInvalid = 'BOT_TOKEN_INVALID';
    case DiscordAccountNotLinked = 'DISCORD_ACCOUNT_NOT_LINKED';
    case DiscordOrganizationAmbiguous = 'DISCORD_ORGANIZATION_AMBIGUOUS';
    case DiscordGuildTaken = 'DISCORD_GUILD_TAKEN';

    // Business Logic
    case AssigneeAlreadyExists = 'ASSIGNEE_ALREADY_EXISTS';
    case TagAlreadyExists = 'TAG_ALREADY_EXISTS';
    case InboxNotGmail = 'INBOX_NOT_GMAIL';
    case InboxNotInOrg = 'INBOX_NOT_IN_ORG';
    case TrelloApiKeyMissing = 'TRELLO_API_KEY_MISSING';
    case TrelloTokenMissing = 'TRELLO_TOKEN_MISSING';
    case TicketNotDeleted = 'TICKET_NOT_DELETED';
}
