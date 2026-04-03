<?php

namespace App\Http\Requests\SavedView;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSavedViewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $orgId = app('current_organization_id');

        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'filter_config' => ['sometimes', 'array:inbox_id,status,priority,type,channel,assignee_id,tag,search'],
            'filter_config.inbox_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('inboxes', 'id')->where('organization_id', $orgId)],
            'filter_config.status' => ['sometimes', 'nullable', 'array'],
            'filter_config.status.*' => ['string', Rule::in(['new', 'in_progress', 'on_hold', 'resolved', 'closed'])],
            'filter_config.priority' => ['sometimes', 'nullable', 'array'],
            'filter_config.priority.*' => ['string', Rule::in(['low', 'normal', 'high', 'critical'])],
            'filter_config.type' => ['sometimes', 'nullable', 'array'],
            'filter_config.type.*' => ['string', Rule::in(['incident', 'question', 'task', 'change'])],
            'filter_config.channel' => ['sometimes', 'nullable', 'array'],
            'filter_config.channel.*' => ['string', Rule::in(['email', 'portal', 'api', 'phone', 'chat'])],
            'filter_config.assignee_id' => ['sometimes', 'nullable', 'uuid', 'exists:users,id'],
            'filter_config.tag' => ['sometimes', 'nullable', 'string', 'max:255'],
            'filter_config.search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_default' => ['sometimes', 'boolean'],
            'default_inbox_id' => ['nullable', 'uuid', Rule::exists('inboxes', 'id')->where('organization_id', $orgId)],
        ];
    }
}
