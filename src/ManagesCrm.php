<?php

namespace Nikba\Nine;

use Illuminate\Http\Client\Response;
use InvalidArgumentException;

trait ManagesCrm
{
    public function sendCrmMessage(string $channelId, string $senderUserId, #[\SensitiveParameter] string $text): array
    {
        if (trim($channelId) === '' || trim($senderUserId) === '' || trim($text) === '') {
            throw new InvalidArgumentException('Channel ID, sender user ID and message text are required');
        }

        return $this->checked($this->request()->post('crm/message/', [
            'channel_id' => $channelId, 'sender_user_id' => $senderUserId, 'text' => $text,
        ]), static fn (array $data) => is_int($data['msg_id'] ?? null) && is_string($data['sent_at'] ?? null));
    }

    public function crmWebhook(): array
    {
        return $this->webhookResult($this->request()->get('crm/webhook/'));
    }

    public function createCrmWebhook(string $crmType, array $events, #[\SensitiveParameter] string $hookUrl, #[\SensitiveParameter] ?string $credentials = null): array
    {
        $body = $this->webhookBody($crmType, $events, $hookUrl, $credentials);

        return $this->webhookResult($this->request()->post('crm/webhook/', $body));
    }

    /** PUT replaces the whole webhook. Pass the GET mask to retain credentials or an empty string to remove them. */
    public function updateCrmWebhook(string $crmType, array $events, #[\SensitiveParameter] string $hookUrl, #[\SensitiveParameter] string $credentials): array
    {
        $body = $this->webhookBody($crmType, $events, $hookUrl, $credentials);

        return $this->webhookResult($this->request()->put('crm/webhook/', $body));
    }

    public function deleteCrmWebhook(): void
    {
        $response = $this->request()->delete('crm/webhook/');
        if ($response->status() !== 204) {
            $this->read($response);
            throw new ApiException($response->status(), 'invalid_response', 'Expected HTTP 204 when deleting a CRM webhook');
        }
    }

    private function webhookBody(string $crmType, array $events, #[\SensitiveParameter] string $hookUrl, #[\SensitiveParameter] ?string $credentials): array
    {
        if (! in_array($crmType, ['bitrix24', 'pipedrive', 'amocrm', 'zoho', 'generic'], true)) {
            throw new InvalidArgumentException('Unknown CRM type');
        }
        if (! $events || ! array_is_list($events) || array_filter($events, static fn ($event) => ! in_array($event, ['chat', 'event'], true))) {
            throw new InvalidArgumentException('Select chat, event or both');
        }
        if (! filter_var($hookUrl, FILTER_VALIDATE_URL) || strtolower((string) parse_url($hookUrl, PHP_URL_SCHEME)) !== 'https') {
            throw new InvalidArgumentException('The webhook URL must use HTTPS');
        }
        $body = ['crm_type' => $crmType, 'events' => array_values(array_unique($events)), 'hook_url' => $hookUrl];
        if ($credentials !== null) {
            $body['credentials'] = $credentials;
        }

        return $body;
    }

    private function webhookResult(Response $response): array
    {
        return $this->checked($response, static fn (array $data) => is_string($data['crm_type'] ?? null)
            && is_string($data['hook_url'] ?? null) && is_array($data['events'] ?? null));
    }
}
