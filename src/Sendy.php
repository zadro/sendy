<?php

namespace Zadro;

/**
 * Sendy API client (https://sendy.co/api): subscribers, lists, brands and campaigns.
 *
 * Config keys: installationUrl, apiKey, listId, timeout (seconds, default 10) and
 * retryWithoutFields (default false).
 *
 * Every method answers ['ok' => bool, 'retry' => bool, 'message' => string]. retry is true only for a
 * network or HTTP failure. message is Sendy's own answer, or why nothing was sent.
 */
class Sendy
{
    /** Statuses never added again. Sendy's API would reactivate them. */
    const BLOCKED = [
        'Bounced',
        'Complained',
    ];

    protected string $installationUrl;
    protected string $apiKey;
    protected string $listId;
    protected int $timeout;
    protected bool $retryWithoutFields;

    public function __construct(array $config)
    {
        $this->installationUrl = rtrim((string) ($config['installationUrl'] ?? ''), '/');
        $this->apiKey          = (string) ($config['apiKey'] ?? '');
        $this->listId          = (string) ($config['listId'] ?? '');
        $this->timeout         = (int) ($config['timeout'] ?? 10);

        $this->retryWithoutFields = (bool) ($config['retryWithoutFields'] ?? false);
    }

    /** The list that subscribe, unsubscribe, delete, status and activeCount work on. */
    public function setListId(string $listId): void
    {
        $this->listId = $listId;
    }

    public function getListId(): string
    {
        return $this->listId;
    }

    /**
     * Add or update a subscriber. $fields are the list's custom fields by personalization tag. With
     * retryWithoutFields, a rejected push is repeated with the address and name only.
     * An Unsubscribed, Bounced or Complained address is not added again: ok is false and message is the status.
     */
    public function subscribe(string $email, string $name = '', array $fields = []): array
    {
        return $this->add($email, $name, $fields, array_merge(self::BLOCKED, ['Unsubscribed']));
    }

    /**
     * subscribe() for someone who unsubscribed: this overrides their opt-out. Call it only when that person has
     * asked to come back and you know the request is theirs (signed in, or confirmed by email).
     * Never use it for imports, syncs or a form anyone can fill with any address. Bounced and Complained
     * addresses are still refused.
     */
    public function resubscribe(string $email, string $name = '', array $fields = []): array
    {
        return $this->add($email, $name, $fields, self::BLOCKED);
    }

    /** Marks the address Unsubscribed; it stays on the list. */
    public function unsubscribe(string $email): array
    {
        if ($this->listId === '' || $email === '') {
            return $this->failure('List ID and email are required.');
        }

        $answer = $this->post('unsubscribe', [
            'list'    => $this->listId,
            'email'   => $email,
            'boolean' => 'true',
        ]);

        $answer['ok'] = $answer['ok'] && $this->isSuccess($answer['message']);

        return $answer;
    }

    /** Removes the address from the list altogether. */
    public function delete(string $email): array
    {
        if ($this->listId === '' || $email === '') {
            return $this->failure('List ID and email are required.');
        }

        $answer = $this->post('api/subscribers/delete.php', [
            'list_id' => $this->listId,
            'email'   => $email,
        ]);

        $answer['ok'] = $answer['ok'] && $this->isSuccess($answer['message']);

        return $answer;
    }

    /** ok means Sendy answered: message is the status (Subscribed, Unsubscribed, ...) or its error. */
    public function status(string $email): array
    {
        if ($this->listId === '' || $email === '') {
            return $this->failure('List ID and email are required.');
        }

        return $this->post('api/subscribers/subscription-status.php', [
            'list_id' => $this->listId,
            'email'   => $email,
        ]);
    }

    /** ok means message is the number of active subscribers. */
    public function activeCount(): array
    {
        if ($this->listId === '') {
            return $this->failure('List ID is required.');
        }

        $answer = $this->post('api/subscribers/active-subscriber-count.php', [
            'list_id' => $this->listId,
        ]);

        $answer['ok'] = $answer['ok'] && ctype_digit($answer['message']);

        return $answer;
    }

    /** ok means message is JSON: the brand ids and names. */
    public function getBrands(): array
    {
        return $this->json($this->post('api/brands/get-brands.php', []));
    }

    /** ok means message is JSON: the list ids and names of one brand. */
    public function getLists(string $brandId, bool $includeHidden = false): array
    {
        if ($brandId === '') {
            return $this->failure('Brand ID is required.');
        }

        return $this->json($this->post('api/lists/get-lists.php', [
            'brand_id'       => $brandId,
            'include_hidden' => $includeHidden ? 'yes' : 'no',
        ]));
    }

    /**
     * $campaign is posted as given, by Sendy's names:
     *   required    from_name, from_email, reply_to, title, subject, html_text
     *   draft       brand_id
     *   send        send_campaign = 1, with list_ids or segment_ids (comma-separated)
     *   optional    plain_text, exclude_list_ids, exclude_segments_ids, query_string,
     *               track_opens, track_clicks, schedule_date_time, schedule_timezone
     */
    public function createCampaign(array $campaign): array
    {
        $answer = $this->post('api/campaigns/create.php', $campaign);

        // "Campaign created", "... and now sending", "Campaign scheduled"
        $answer['ok'] = $answer['ok'] && strpos($answer['message'], 'Campaign ') === 0;

        return $answer;
    }

    protected function add(string $email, string $name, array $fields, array $blocked): array
    {
        if ($this->listId === '' || $email === '') {
            return $this->failure('List ID and email are required.');
        }

        // a status check that cannot reach Sendy sends nothing
        $status = $this->status($email);

        if (! $status['ok']) {
            return $status;
        }

        if (in_array($status['message'], $blocked, true)) {
            $status['ok'] = false;

            return $status;
        }

        $core = [
            'list'    => $this->listId,
            'email'   => $email,
            'name'    => $name,
            'boolean' => 'true',
        ];

        // the left side wins, so a custom field cannot replace a core value
        $answer = $this->post('subscribe', $core + $fields);

        if ($this->retryWithoutFields && $fields && $answer['ok'] && ! $this->isSubscribed($answer['message'])) {
            $answer = $this->post('subscribe', $core);
        }

        $answer['ok'] = $answer['ok'] && $this->isSubscribed($answer['message']);

        return $answer;
    }

    protected function isSubscribed(string $message): bool
    {
        return $this->isSuccess($message) || $message === 'Already subscribed.';
    }

    protected function isSuccess(string $message): bool
    {
        return $message === 'true' || $message === '1';
    }

    protected function json(array $answer): array
    {
        $answer['ok'] = $answer['ok'] && is_array(json_decode($answer['message'], true));

        return $answer;
    }

    protected function failure(string $message, bool $retry = false): array
    {
        return [
            'ok'      => false,
            'retry'   => $retry,
            'message' => $message,
        ];
    }

    protected function post(string $path, array $data): array
    {
        // the API key is never sent in the clear
        if (stripos($this->installationUrl, 'https://') !== 0 || $this->apiKey === '') {
            return $this->failure('An https installation URL and an API key are required.');
        }

        $ch = curl_init($this->installationUrl . '/' . $path);

        // no redirects: a redirected POST would carry the API key to another address
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query(['api_key' => $this->apiKey] + $data),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
            CURLOPT_TIMEOUT        => $this->timeout,
        ]);

        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        if ($body === false) {
            return $this->failure(curl_error($ch), true);
        }

        if ($code !== 200) {
            return $this->failure('HTTP ' . $code, true);
        }

        return [
            'ok'      => true,
            'retry'   => false,
            'message' => trim($body),
        ];
    }
}
