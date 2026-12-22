# Sendy PHP Client

[![Version](https://img.shields.io/packagist/v/zadro/sendy.svg?style=flat-square)](https://packagist.org/packages/zadro/sendy)
[![Downloads](https://img.shields.io/packagist/dt/zadro/sendy.svg?style=flat-square)](https://packagist.org/packages/zadro/sendy)
[![PHP](https://img.shields.io/packagist/php-v/zadro/sendy.svg?style=flat-square)](https://packagist.org/packages/zadro/sendy)
[![License](https://img.shields.io/packagist/l/zadro/sendy.svg?style=flat-square)](LICENSE)

A small PHP client for the [Sendy.co](https://sendy.co/api) API: subscribers, lists, brands and campaigns. It needs PHP 7.4 or newer and curl, with no other dependencies.

Built by [Zadro Solutions](https://www.zadrosolutions.com).

- Requires an `https` install URL, so your API key is never sent in the clear
- Does not follow redirects
- Times out instead of hanging
- Tells network failures apart from Sendy's own errors, so you know what to retry

## Install

```bash
composer require zadro/sendy
```

## Set up

```php
use Zadro\Sendy;

$sendy = new Sendy([
    'installationUrl' => 'https://sendy.example.com',
    'apiKey'          => 'your-api-key',
    'listId'          => 'your-list-id',
]);
```

| Key | Required | Meaning |
|---|---|---|
| `installationUrl` | yes | Your Sendy install, starting with `https://` |
| `apiKey` | yes | From Sendy's settings |
| `listId` | for subscriber calls | The ID shown under "View all lists" |
| `timeout` | no | Seconds, default 10 |
| `retryWithoutFields` | no | If Sendy rejects a signup that has custom fields, send it again with email and name only. Default `false` |

## Replies

Every API call returns the same shape:

```php
['ok' => true, 'retry' => false, 'message' => 'true']
```

- `ok`: the call did what you asked
- `retry`: a network or HTTP failure, so trying again later makes sense
- `message`: Sendy's own answer, or why nothing was sent

## Subscribers

```php
// add or update; custom fields are keyed by their personalization tag
$sendy->subscribe('jane@example.com', 'Jane Doe', ['Company' => 'Acme']);

// an Unsubscribed, Bounced or Complained address is left alone:
// ['ok' => false, 'retry' => false, 'message' => 'Unsubscribed']

// overrides an unsubscribe, see "Resubscribing" below
$sendy->resubscribe('jane@example.com', 'Jane Doe');

$sendy->unsubscribe('jane@example.com');   // stays on the list as Unsubscribed
$sendy->delete('jane@example.com');        // removed from the list

$sendy->status('jane@example.com');        // message: Subscribed, Unsubscribed, Bounced, ...
$sendy->activeCount();                     // message: the number of active subscribers
```

For `status`, `ok` means Sendy answered. Read `message` to see whether it is a status or an error.

To work on another list:

```php
$sendy->setListId('another-list-id');
$sendy->getListId();
```

## Resubscribing

Sendy's API reactivates an unsubscribed address when it is subscribed again. `subscribe()` prevents that. `resubscribe()` does it on purpose.

Call `resubscribe()` only when the person has asked to come back and you know the request is theirs, for example they are signed in or have confirmed by email. Do not use it for imports, syncs or a public form where anyone can type any address. `Bounced` and `Complained` addresses are refused by both methods.

## Brands and lists

```php
$brands = $sendy->getBrands();
$lists  = $sendy->getLists('1');          // add true to include hidden lists

if ($lists['ok']) {
    $data = json_decode($lists['message'], true);
}
```

## Campaigns

Fields use Sendy's own names. This saves a draft:

```php
$sendy->createCampaign([
    'brand_id'   => '1',
    'from_name'  => 'Acme',
    'from_email' => 'news@example.com',
    'reply_to'   => 'hello@example.com',
    'title'      => 'January update',
    'subject'    => 'What is new in January',
    'html_text'  => '<p>Hello [Name,fallback=there]</p><p><unsubscribe>Unsubscribe</unsubscribe></p>',
]);
```

To send it, add `'send_campaign' => 1` with `list_ids` or `segment_ids` (comma-separated). To schedule it, also add `schedule_date_time` and, optionally, `schedule_timezone`. Sending and scheduling need Sendy's cron job set up.

## License

MIT
