# API Error Codes

Every JSON error response includes a machine-readable `code` field alongside the human-readable `message`. Clients should match on `code` for programmatic error handling instead of string-matching on `message`.

## Response Format

```json
{
  "message": "Human-readable description (may be in Dutch)",
  "code": "SCREAMING_SNAKE_CASE_ERROR_CODE",
  "errors": {}
}
```

The `errors` field is only present for `VALIDATION_ERROR` responses.

## Error Code Catalogue

### Infrastructure

| Code | HTTP Status | Description |
|------|-------------|-------------|
| `VALIDATION_ERROR` | 422 | Request failed validation. See `errors` field for per-field details. |
| `RESOURCE_NOT_FOUND` | 404 | The requested resource does not exist (or is not accessible). |
| `FORBIDDEN` | 403 | The authenticated user is not authorized for this action. |
| `SERVER_ERROR` | 500 | An unexpected server error occurred. |

### Authentication

| Code | HTTP Status | Description |
|------|-------------|-------------|
| `INVALID_CREDENTIALS` | 401 | Email and/or password are incorrect. |
| `ACCOUNT_DEACTIVATED` | 403 | The user account has been deactivated by an administrator. |
| `RATE_LIMIT_EXCEEDED` | 429 | Too many login attempts. Retry after the `Retry-After` header value. |

### Organization / Tenancy

| Code | HTTP Status | Description |
|------|-------------|-------------|
| `ORG_HEADER_REQUIRED` | 422 | The `X-Organization-Id` header is missing from the request. |
| `ORG_MEMBERSHIP_REQUIRED` | 403 | The authenticated user is not a member of the specified organization. |
| `ADMIN_REQUIRED` | 403 | This endpoint requires an admin role. |

### Webhook

| Code | HTTP Status | Description |
|------|-------------|-------------|
| `WEBHOOK_SIGNATURE_MISSING` | 401 | The `X-Postmark-Signature` header is missing. |
| `WEBHOOK_SIGNATURE_INVALID` | 401 | The webhook signature does not match the expected value. |

### Business Logic

| Code | HTTP Status | Description |
|------|-------------|-------------|
| `ASSIGNEE_ALREADY_EXISTS` | 422 | The user is already assigned to this ticket. |
| `TAG_ALREADY_EXISTS` | 422 | A tag with this name already exists in the organization. |
| `INBOX_NOT_GMAIL` | 422 | Gmail sync was requested on a non-Gmail inbox. |
| `INBOX_NOT_IN_ORG` | 422 | The specified inbox does not belong to this organization. |
| `TRELLO_API_KEY_MISSING` | 422 | The Trello API key is not configured on the server. |
| `TRELLO_TOKEN_MISSING` | 422 | The organization has no Trello API token configured. |
| `TICKET_NOT_DELETED` | 422 | Cannot restore a ticket that is not soft-deleted. |

## Frontend Usage

The `ApiError` TypeScript interface now includes an optional `code` field:

```typescript
export interface ApiError {
  message: string;
  code?: string;
  errors?: Record<string, string[]>;
}
```

Use `error.code` for programmatic branching instead of matching on `error.message`:

```typescript
if (error.code === 'ASSIGNEE_ALREADY_EXISTS') {
  // handle duplicate assignee
}
```
