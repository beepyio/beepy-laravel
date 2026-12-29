<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/beepyio/beepy-laravel/main/.github/assets/beepy-laravel-banner-dark.svg">
    <img alt="beepy. and the Laravel logo, then the command composer require beepyio/beepy-laravel" src="https://raw.githubusercontent.com/beepyio/beepy-laravel/main/.github/assets/beepy-laravel-banner-light.svg" width="560">
  </picture>
</p>

<p align="center">
  <strong>Get a ping on your phone when your Laravel app needs you.</strong><br>
  Send posts and asks to yourself and your team in the Beepy mobile app.
</p>

<p align="center">
  <a href="https://packagist.org/packages/beepyio/beepy-laravel"><img alt="packagist version" src="https://img.shields.io/packagist/v/beepyio/beepy-laravel?label=packagist&color=264D83&style=flat-square&labelColor=13253D"></a>
  <a href="https://github.com/beepyio/beepy-laravel/actions/workflows/ci.yml"><img alt="CI" src="https://github.com/beepyio/beepy-laravel/actions/workflows/ci.yml/badge.svg?branch=main"></a>
  <a href="https://github.com/beepyio/beepy-laravel/blob/main/LICENSE"><img alt="License: MIT" src="https://img.shields.io/badge/license-MIT-545B65?style=flat-square&labelColor=13253D"></a>
</p>

<p align="center">
  <a href="https://docs.beepy.io/sdks/laravel">Docs</a> ·
  <a href="https://docs.beepy.io/api">API reference</a> ·
  <a href="https://app.beepy.io">Web dashboard</a> ·
  <a href="https://beepy.io/support">Support</a>
</p>

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/beepyio/beepy-laravel/main/.github/assets/beepy-sdk-ask-story-dark.png">
    <img alt="An ask in Beepy: Ship v2.4.1 to production? Approve: approved by Dana Whitfield after 42s, the deploy runs. Deny: denied by Dana Whitfield after 1m 5s, nothing is deployed." src="https://raw.githubusercontent.com/beepyio/beepy-laravel/main/.github/assets/beepy-sdk-ask-story-light.png" width="584">
  </picture>
</p>

## Install

```sh
composer require beepyio/beepy-laravel
```

You need Laravel 12 or 13, PHP 8.3 or newer, and the **Beepy mobile app** on your phone ([App Store](https://apps.apple.com/app/beepy/id6846029689) · [Google Play](https://play.google.com/store/apps/details?id=io.beepy.app)).

## API key

Make a key in the [web dashboard](https://app.beepy.io), in the channel's settings under **Credentials**. Put it in `.env`, never in code. To send an ask and wait for its answer, the key needs the permissions `asks:write` and `own:read`.

```dotenv
BEEPY_API_KEY=
```

## First post

Beepy is a notification channel: return `beepy` from `via()`.

```php
class DeployFinished extends Notification
{
    public function via(object $notifiable): array { return ['beepy']; }

    public function toBeepy(object $notifiable): BeepyMessage
    {
        return BeepyMessage::create('Deploy finished')->text('api v2.4.1 is live');
    }
}

Notification::route('beepy', $channelId)->notify(new DeployFinished);  // or routeNotificationForBeepy() on a model
```

It reaches your Beepy workspace, not your own app's users. To reach your app's own users, with their consent, there is [Beepy Connect](https://docs.beepy.io/connect). A key for several channels and no default channel also needs the channel's ID.

## Ask and wait for the answer

```php
$result = Beepy::asks()->createAndWait([...], timeout: 600);  // in a job or a command, not a web request
```

Asks need a paid plan (Pro or higher).

Laravel stops a job after 60 seconds unless you change it: set the job's `$timeout` two minutes above the wait, and `retry_after` of the queue connection above that `$timeout`. Set `$tries = 1`, or a second try asks again.

`$result->approved()` is true only for **Approve**. Deny, no answer, an expired or canceled ask: all false. A stand-in's answer and a test key's answer count too: check `answered_as` and `source` in `$result->ask->answer` when they must not. An idempotency key of your own belongs to one ask: a used one returns the old ask with its old answer. The array is the same as in the [PHP SDK](https://github.com/beepyio/beepy-php#ask-and-wait-for-the-answer).

### Show exactly what a yes starts

With `details` the ask shows what will run, letter for letter, and where. `approvedFor()` is true only for a yes to exactly that:

```php
$command = './deploy.sh --env production';
$where = 'api-prod · /srv/api';

$result = Beepy::asks()->createAndWait([
    'title' => 'Deploy to production?',
    'questions' => [['key' => 'confirm', 'options' => [
        ['key' => 'approve', 'label' => 'Approve', 'recommended' => true],
        ['key' => 'deny', 'label' => 'Deny'],
    ]]],
    'details' => ['runs' => $command, 'runs_kind' => 'command', 'where' => $where, 'tied' => true],
], timeout: 600);
if ($result->approvedFor($command, $where)) { /* start exactly this command, once */ }
```

- **Compare with what you are about to start**, right before you start it, not with what the ask holds. When the command has changed since, ask again, with the ID of the old ask in `replaces` of the `details`.
- **Every doubt is a no:** an ask without `details`, one more space, a `where` that only one side names.
- **`'tied' => true` is your promise** that you start only what `runs` and `where` show, once. Beepy cannot check it, and the SDK does not know whether a yes was used before.
- **Hide secrets yourself:** put `…` in the place of each and count them in `hidden_parts`, then compare with that same text. Never hide what a shell acts on.

When Beepy does not show exactly the `details` you sent, the ask is canceled and the call throws a `DetailsException`. More about it is in the [PHP SDK](https://github.com/beepyio/beepy-php#show-exactly-what-a-yes-starts).

## Report a run

Report a job's progress, from start to end. Like asks, runs need a paid plan (Pro or higher). `Beepy::runs()` has the methods of the [PHP SDK](https://github.com/beepyio/beepy-php#report-a-run).

## Check a webhook signature

Beepy signs every webhook event. The middleware checks it with `BEEPY_WEBHOOK_SECRET` from `.env` and responds with `400` when the signature is wrong. The event is in `$request->attributes->get('beepy_event')`. An event can arrive more than once: skip an `$event->id` you have already handled.

```php
Route::post('/webhooks/beepy', BeepyWebhookController::class)->middleware('beepy.webhook');
```

Laravel responds with `419` to a webhook in `routes/web.php`: put the route in `routes/api.php` (`php artisan install:api` makes the file, and its paths start with `/api`), or [exclude its path](https://laravel.com/docs/csrf#csrf-excluding-uris) from the CSRF check.

## Errors and retries

Calls are tried up to 3 times with the same idempotency key when another try can help. A quota and other `4xx` errors come back at once. The exceptions are those of the [PHP SDK](https://github.com/beepyio/beepy-php#errors-and-retries).

## Test your code

Call `Beepy::fake()` and say what the person answers: no network, no API key, no real wait. This method goes into a feature test; `deploy` is your own command that sends the ask.

```php
public function test_a_denied_deploy(): void
{
    Beepy::fake()->deny();
    $this->artisan('deploy v2.4.1')->run();

    Beepy::assertAskSent(fn (array $ask) => $ask['title'] === 'Ship v2.4.1?');
    Beepy::assertPostSent(0);
}
```

Check what was sent with `Beepy::assertPostSent()`, `assertAskSent()` and `assertNothingSent()`.

An ask without an answer in the script fails the test. If your code or Laravel catches that error, `Beepy::assertAskSent()` still reports it. A line of the script that no ask took is not reported, so check `Beepy::assertAskSent()` too. There are also `approve()`, `expire()`, `noAnswer()`, `fail($status, $code)` and `noNetwork()`.

To try the real API, use a test key (`bpy_test_…`) with `test_outcome`.

## Versions and support

Laravel 12 on PHP 8.3 to 8.5, Laravel 13 on PHP 8.3 to 8.6. An old version is dropped only in a minor release. While the version starts with 0, a minor release may also change a name; the changelog says when.

- **Docs:** [Laravel](https://docs.beepy.io/sdks/laravel) · [API reference](https://docs.beepy.io/api) · [Webhooks](https://docs.beepy.io/api/webhooks)
- **Help:** [Beepy support](https://beepy.io/support) for your account or delivery; [issues](https://github.com/beepyio/beepy-laravel/issues) for a bug in this package.
- **Security:** report problems privately, as [`SECURITY.md`](https://github.com/beepyio/beepy-laravel/blob/main/SECURITY.md) describes.
- **Privacy and terms:** [Privacy Policy](https://beepy.io/privacy) · [Terms of Service](https://beepy.io/terms)
- **License:** [MIT](https://github.com/beepyio/beepy-laravel/blob/main/LICENSE). The Beepy name and logos are trademarks of Joystery Ltd and are not covered by it. The Laravel logo belongs to Laravel. Beepy is not affiliated with Laravel.
