<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Unit\Assistant;

use App\Services\Assistant\AssistantSentryScrubber;
use Illuminate\Http\Request;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Stacktrace;
use Sentry\State\Scope;
use Tests\TestCase;

/**
 * App\Services\Assistant\AssistantSentryScrubber
 */
class AssistantSentryScrubberTest extends TestCase
{
    private const SECRET = 'Which invoices does Acme owe?';

    private function event(string $url): Event
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => $url,
            'method' => 'POST',
            'data' => ['messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => self::SECRET]]]]],
        ]);
        $event->setBreadcrumb([
            new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'log', 'assistant turn', ['body' => self::SECRET], 1.5),
        ]);

        return $event;
    }

    public function testDropsTheBodyAndBreadcrumbDataOfAnAssistantRequest()
    {
        $event = AssistantSentryScrubber::beforeSend($this->event('https://invoicing.co/api/v1/assistant/messages'));

        $this->assertArrayNotHasKey('data', $event->getRequest());
        $this->assertSame('https://invoicing.co/api/v1/assistant/messages', $event->getRequest()['url']);
        $this->assertSame('POST', $event->getRequest()['method']);

        $crumb = $event->getBreadcrumbs()[0];
        $this->assertSame([], $crumb->getMetadata());
        $this->assertSame('assistant turn', $crumb->getMessage());
        $this->assertSame('log', $crumb->getCategory());
        $this->assertSame(1.5, $crumb->getTimestamp());

        $this->assertStringNotContainsString(self::SECRET, print_r($event, true));
    }

    public function testLeavesEveryOtherRouteUntouched()
    {
        $original = $this->event('https://invoicing.co/api/v1/invoices');
        $event = AssistantSentryScrubber::beforeSend($original);

        $this->assertSame($original, $event);
        $this->assertSame(self::SECRET, $event->getRequest()['data']['messages'][0]['content'][0]['text']);
        $this->assertSame(['body' => self::SECRET], $event->getBreadcrumbs()[0]->getMetadata());

        // A path that only mentions the assistant elsewhere.
        $event = AssistantSentryScrubber::beforeSend($this->event('https://invoicing.co/api/v1/invoices?q=/api/v1/assistant/'));
        $this->assertArrayHasKey('data', $event->getRequest());
    }

    public function testFallsBackToTheRequestBeingHandled()
    {
        $event = Event::createEvent();
        $event->setRequest(['data' => self::SECRET]);
        $this->app->instance('request', Request::create('/api/v1/assistant/messages', 'POST'));

        $this->assertArrayNotHasKey('data', AssistantSentryScrubber::beforeSend($event)->getRequest());

        $event->setRequest(['data' => self::SECRET]);
        $this->app->instance('request', Request::create('/api/v1/clients', 'POST'));

        $this->assertArrayHasKey('data', AssistantSentryScrubber::beforeSend($event)->getRequest());
    }

    public function testDropsAnAssistantTransaction()
    {
        $transaction = Event::createTransaction();
        $transaction->setRequest(['url' => 'https://invoicing.co/api/v1/assistant/messages']);
        $this->assertNull(AssistantSentryScrubber::beforeSendTransaction($transaction));

        $other = Event::createTransaction();
        $other->setRequest(['url' => 'https://invoicing.co/api/v1/invoices']);
        $this->assertSame($other, AssistantSentryScrubber::beforeSendTransaction($other));
    }

    public function testScrubsTheTurnsRoutes()
    {
        $event = AssistantSentryScrubber::beforeSend($this->event('https://invoicing.co/api/v1/assistant/messages/VolejRejNm?after=3'));
        $this->assertArrayNotHasKey('data', $event->getRequest());
        $this->assertSame([], $event->getBreadcrumbs()[0]->getMetadata());

        // The arguments of the calls in its stack trace, too.
        foreach (['assistant/messages' => [], 'invoices' => ['text' => 'which invoices?']] as $path => $vars) {
            $event = $this->event("https://invoicing.co/api/v1/{$path}");
            $frame = new Frame('input', 'app/File.php', 1, null, null, ['text' => 'which invoices?']);
            $event->setExceptions([new ExceptionDataBag(new \RuntimeException('lost'), new Stacktrace([$frame]))]);
            AssistantSentryScrubber::beforeSend($event);
            $this->assertSame($vars, $frame->getVars());
        }

        $transaction = Event::createTransaction();
        $transaction->setRequest(['url' => 'https://invoicing.co/api/v1/assistant/messages/VolejRejNm']);
        $this->assertNull(AssistantSentryScrubber::beforeSendTransaction($transaction));
    }

    public function testScrubsTheJobThatRunsATurn()
    {
        // A queued job has a placeholder request at `/`: the job marks its
        // scope instead.
        $this->app->instance('request', Request::create('/', 'GET'));
        $hub = SentrySdk::getCurrentHub();
        $hub->pushScope();

        try {
            AssistantSentryScrubber::markJob();

            $scope = null;
            $hub->configureScope(function (Scope $current) use (&$scope) {
                $scope = $current;
            });

            $event = Event::createEvent();
            $event->setBreadcrumb([new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'log', 'assistant relay failed', ['body' => self::SECRET], 1.5)]);
            $event = AssistantSentryScrubber::beforeSend($scope->applyToEvent($event));

            $this->assertSame([], $event->getBreadcrumbs()[0]->getMetadata());
            $this->assertStringNotContainsString(self::SECRET, print_r($event, true));

            $transaction = $scope->applyToEvent(Event::createTransaction());
            $this->assertNull(AssistantSentryScrubber::beforeSendTransaction($transaction));
        } finally {
            $hub->popScope();
        }

        // Its transaction, by name, even before the mark.
        $transaction = Event::createTransaction();
        $transaction->setTransaction('App\Jobs\Assistant\StreamAssistantTurn');
        $this->assertNull(AssistantSentryScrubber::beforeSendTransaction($transaction));

        // Another job's events are left as they were.
        $event = Event::createEvent();
        $event->setBreadcrumb([new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'log', 'x', ['body' => 'kept'], 1.5)]);
        $this->assertSame(['body' => 'kept'], AssistantSentryScrubber::beforeSend($event)->getBreadcrumbs()[0]->getMetadata());
    }

    public function testScrubsTheMcpEndpointToo()
    {
        // The model's queries and whole records travel through it.
        foreach (['https://invoicing.co/api/v1/mcp', 'https://invoicing.co/api/v1/mcp/'] as $url) {
            $event = AssistantSentryScrubber::beforeSend($this->event($url));

            $this->assertArrayNotHasKey('data', $event->getRequest(), $url);
            $this->assertSame([], $event->getBreadcrumbs()[0]->getMetadata());
            $this->assertStringNotContainsString(self::SECRET, print_r($event, true));

            $transaction = Event::createTransaction();
            $transaction->setRequest(['url' => $url]);
            $this->assertNull(AssistantSentryScrubber::beforeSendTransaction($transaction));
        }

        // By the request being handled.
        $event = Event::createEvent();
        $event->setRequest(['data' => self::SECRET]);
        $this->app->instance('request', Request::create('/api/v1/mcp', 'POST'));
        $this->assertArrayNotHasKey('data', AssistantSentryScrubber::beforeSend($event)->getRequest());

        // Not a route that only starts the same way.
        $this->app->instance('request', Request::create('/api/v1/clients', 'POST'));
        $event = AssistantSentryScrubber::beforeSend($this->event('https://invoicing.co/api/v1/mcp_settings'));
        $this->assertArrayHasKey('data', $event->getRequest());
    }

    public function testFiltersTheCredentialHeadersOnEveryRoute()
    {
        $headers = [
            'x-api-token' => ['a-token'],
            'X-API-PASSWORD' => ['a-password'],
            'x-api-password-base64' => 'YS1wYXNzd29yZA==',
            'x-api-secret' => ['a-secret'],
            'content-type' => ['application/json'],
            'x-client-version' => ['5.2.0'],
        ];
        $filtered = [
            'x-api-token' => ['[Filtered]'],
            'X-API-PASSWORD' => ['[Filtered]'],
            'x-api-password-base64' => '[Filtered]',
            'x-api-secret' => ['[Filtered]'],
            'content-type' => ['application/json'],
            'x-client-version' => ['5.2.0'],
        ];

        // Another route's error event: the headers only, nothing else.
        $event = $this->event('https://invoicing.co/api/v1/invoices');
        $event->setRequest($event->getRequest() + ['headers' => $headers]);
        $event = AssistantSentryScrubber::beforeSend($event);

        $this->assertSame($filtered, $event->getRequest()['headers']);
        $this->assertSame(self::SECRET, $event->getRequest()['data']['messages'][0]['content'][0]['text']);
        $this->assertSame(['body' => self::SECRET], $event->getBreadcrumbs()[0]->getMetadata());

        // An assistant route's too.
        $event = $this->event('https://invoicing.co/api/v1/assistant/messages');
        $event->setRequest($event->getRequest() + ['headers' => $headers]);
        $this->assertSame($filtered, AssistantSentryScrubber::beforeSend($event)->getRequest()['headers']);

        // And another route's transaction.
        $transaction = Event::createTransaction();
        $transaction->setRequest(['url' => 'https://invoicing.co/api/v1/invoices', 'headers' => $headers]);
        $this->assertSame($filtered, AssistantSentryScrubber::beforeSendTransaction($transaction)->getRequest()['headers']);

        // An event without headers is left as it was.
        $event = Event::createEvent();
        $event->setRequest(['url' => 'https://invoicing.co/api/v1/invoices']);
        $this->assertSame(['url' => 'https://invoicing.co/api/v1/invoices'], AssistantSentryScrubber::beforeSend($event)->getRequest());
    }

    public function testIsTheSentryClientsBeforeSend()
    {
        $this->assertSame([AssistantSentryScrubber::class, 'beforeSend'], config('sentry.before_send'));
        $this->assertSame([AssistantSentryScrubber::class, 'beforeSendTransaction'], config('sentry.before_send_transaction'));

        // The options the SDK builds from the config accept them and run them.
        $options = new Options([
            'before_send' => config('sentry.before_send'),
            'before_send_transaction' => config('sentry.before_send_transaction'),
        ]);

        $event = ($options->getBeforeSendCallback())($this->event('https://invoicing.co/api/v1/assistant/messages'), null);
        $this->assertArrayNotHasKey('data', $event->getRequest());
        $this->assertNull(($options->getBeforeSendTransactionCallback())(
            Event::createTransaction()->setRequest(['url' => 'https://invoicing.co/api/v1/assistant/consent']),
            null,
        ));
    }
}
