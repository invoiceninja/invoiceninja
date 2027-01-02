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

namespace Tests\Feature;

use App\Factory\CompanyGatewayFactory;
use App\Factory\CompanyUserFactory;
use App\Factory\DesignFactory;
use App\Factory\GroupSettingFactory;
use App\Jobs\Entity\ZipEntity;
use App\Jobs\RecurringInvoice\UpdateRecurring;
use App\Models;
use App\Services\PdfMaker\BatchPdfService;
use App\Services\Template\TemplateAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

class BulkActionMatrixTest extends BulkActionTestCase
{
    // Each endpoint also accepts archive, restore and delete.
    private const ROUTES = [
        'bank_integrations' => [Models\BankIntegration::class],
        'bank_transactions' => [Models\BankTransaction::class, 'convert_matched', 'unlink'],
        'bank_transaction_rules' => [Models\BankTransactionRule::class],
        'clients' => [Models\Client::class, 'template', 'assign_group', 'bulk_update', 'clone'],
        'company_gateways' => [Models\CompanyGateway::class],
        'credits' => [Models\Credit::class, 'email', 'bulk_download', 'bulk_print', 'mark_paid', 'clone_to_credit', 'history', 'mark_sent', 'download', 'send_email', 'template'],
        'designs' => [Models\Design::class, 'clone'],
        'documents' => [Models\Document::class, 'download'],
        'expenses' => [Models\Expense::class, 'bulk_update', 'bulk_categorize', 'template'],
        'expense_categories' => [Models\ExpenseCategory::class],
        'group_settings' => [Models\GroupSetting::class],
        'invoices' => [Models\Invoice::class, 'email', 'send_email', 'mark_paid', 'mark_sent', 'download', 'bulk_download', 'bulk_print', 'template', 'cancel', 'auto_bill', 'clone_to_invoice', 'convert_to_purchase_order', 'set_payment_link', 'history', 'delivery_note'],
        'locations' => [Models\Location::class],
        'payments' => [Models\Payment::class, 'email', 'email_receipt', 'template'],
        'payment_terms' => [Models\PaymentTerm::class],
        'products' => [Models\Product::class, 'set_tax_id'],
        'projects' => [Models\Project::class, 'invoice', 'template'],
        'purchase_orders' => [Models\PurchaseOrder::class, 'template', 'email', 'bulk_download', 'bulk_print', 'mark_sent', 'download', 'send_email', 'add_to_inventory', 'expense', 'cancel'],
        'quotes' => [Models\Quote::class, 'template', 'convert', 'convert_to_invoice', 'convert_to_project', 'email', 'bulk_download', 'bulk_print', 'clone_to_quote', 'convert_to_purchase_order', 'approve', 'download', 'send_email', 'mark_sent', 'cancel'],
        'recurring_expenses' => [Models\RecurringExpense::class, 'start', 'stop'],
        'recurring_invoices' => [Models\RecurringInvoice::class, 'increase_prices', 'update_prices', 'start', 'stop', 'send_now', 'set_payment_link', 'bulk_update', 'auto_bill', 'auto_bill_enabled'],
        'recurring_quotes' => [Models\RecurringQuote::class],
        'task_schedulers' => [Models\Scheduler::class],
        'tasks' => [Models\Task::class, 'bulk_update', 'template', 'start', 'stop'],
        'task_statuses' => [Models\TaskStatus::class],
        'tags' => [Models\Tag::class],
        'tax_rates' => [Models\TaxRate::class],
        'tokens' => [Models\CompanyToken::class],
        'vendors' => [Models\Vendor::class],
        'users' => [Models\User::class],
        'webhooks' => [Models\Webhook::class],
        'subscriptions' => [Models\Subscription::class, 'assign_invoice'],
    ];

    private const ADMIN_ONLY = [
        'bank_integrations', 'bank_transaction_rules', 'company_gateways', 'tags', 'task_statuses', 'users',
    ];

    public static function endpoints(): iterable
    {
        foreach (self::ROUTES as $route => $definition) {
            yield $route => [$route];
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        Storage::fake('local');
        Bus::fake();
        Mail::fake();
    }

    private function record(string $route, Models\User $owner, ?Models\Company $company = null): Model
    {
        $company ??= $this->company;
        $attributes = ['company_id' => $company->id, 'user_id' => $owner->id];
        $class = self::ROUTES[$route][0];

        if ($route === 'users') {
            $user = Models\User::factory()->create([
                'account_id' => $company->account_id,
                'email' => Str::random().'@example.com',
                'phone' => null,
            ]);
            CompanyUserFactory::create($user->id, $company->id, $company->account_id)->save();

            return $user;
        }

        if ($route === 'documents') {
            $parent = $this->record('clients', $owner, $company);
            // Keep document ownership independent from the parent permission.
            $document = Models\Document::factory()->make([
                'company_id' => $company->id,
                'user_id' => $this->adminUser->id,
                'disk' => 'local',
                'url' => Str::random(16).'.pdf',
                'type' => 'pdf',
            ]);
            $parent->documents()->save($document);
            Storage::disk('local')->put($document->url, 'test file');

            return $document;
        }

        $record = match ($route) {
            'designs' => DesignFactory::create($company->id, $owner->id)->forceFill(['name' => Str::random()]),
            'company_gateways' => CompanyGatewayFactory::create($company->id, $owner->id)
                ->forceFill(['gateway_key' => 'd14dd26a37cecc30fdd65700bfb55b23']),
            'group_settings' => GroupSettingFactory::create($company->id, $owner->id)->forceFill(['name' => Str::random()]),
            'payment_terms' => (new Models\PaymentTerm())->forceFill($attributes + ['num_days' => 30, 'name' => Str::random()]),
            'tokens' => (new Models\CompanyToken())->forceFill($attributes + [
                'name' => Str::random(), 'token' => Str::random(64), 'account_id' => $company->account_id, 'is_system' => false,
            ]),
            'webhooks' => (new Models\Webhook())->forceFill($attributes + [
                'event_id' => 1, 'target_url' => 'https://example.com/'.Str::random(), 'format' => 'JSON',
            ]),
            default => $class::factory()->make($attributes + match ($route) {
                'invoices', 'quotes', 'credits' => [
                    'client_id' => $this->client->id, 'status_id' => $class::STATUS_SENT,
                    'number' => Str::random(), 'due_date' => now()->addMonth()->toDateString(),
                ],
                'purchase_orders' => ['vendor_id' => $this->vendor->id, 'status_id' => Models\PurchaseOrder::STATUS_SENT],
                'payments', 'projects', 'tasks', 'locations', 'recurring_quotes', 'recurring_invoices' => ['client_id' => $this->client->id],
                'bank_integrations' => ['account_id' => $company->account_id],
                'bank_transactions' => ['bank_integration_id' => $this->record('bank_integrations', $owner, $company)->id],
                'task_schedulers' => ['is_deleted' => false],
                'vendors' => ['currency_id' => 1],
                default => [],
            }),
        };
        if (in_array($route, ['invoices', 'quotes'], true)) {
            $record->line_items = collect($record->line_items)->map(function ($item) {
                $item->product_cost = 5;

                return $item;
            })->all();
        }
        $record->save();

        return $record;
    }

    private function postBulk(string $route, string $token, string $action, array $records, array $extra = []): TestResponse
    {
        // listResponse resets the controller's entity type. Each HTTP request needs a fresh controller.
        $this->app['router']->current()?->flushController();

        if ($route === 'users') {
            $this->withHeader('X-API-PASSWORD', config('ninja.testvars.password'));
        }

        return $this->withHeaders($this->apiHeaders($token))->postJson("/api/v1/{$route}/bulk", [
            'action' => $action,
            'ids' => array_map(fn (Model $model) => $model->hashed_id, $records),
        ] + $extra);
    }

    #[DataProvider('endpoints')]
    public function testAdminCanProcessTheEntireSelection(string $route): void
    {
        $this->assertProcessesBoth($route, $this->adminToken, [
            $this->record($route, $this->adminUser),
            $this->record($route, $this->restrictedUser),
        ]);
    }

    private function assertProcessesBoth(string $route, string $token, array $records): void
    {
        // Documents implement deletion only. Their archive and restore methods are empty.
        if ($route === 'documents') {
            $this->postBulk($route, $token, 'delete', $records)->assertOk();
            foreach ($records as $record) {
                $this->assertModelMissing($record);
                Storage::disk('local')->assertMissing($record->url);
            }

            return;
        }

        $this->postBulk($route, $token, 'archive', $records)->assertOk();
        foreach ($records as $record) {
            $this->assertSoftDeleted($record);
        }

        $this->postBulk($route, $token, 'restore', $records)->assertOk();
        foreach ($records as $record) {
            $this->assertNotSoftDeleted($record);
        }
    }

    public static function editableEndpoints(): iterable
    {
        foreach (self::endpoints() as $route => $arguments) {
            if (!in_array($route, self::ADMIN_ONLY, true)) {
                yield $route => $arguments;
            }
        }
    }

    #[DataProvider('editableEndpoints')]
    public function testOwnerAndAssigneeCanProcessBothRecords(string $route): void
    {
        $this->assertProcessesBoth($route, $this->restrictedToken, [
            $this->record($route, $this->restrictedUser),
            $this->assignedOrOwned($route),
        ]);
    }

    private function assignedOrOwned(string $route): Model
    {
        $record = $this->record($route, $this->restrictedUser);
        $subject = $route === 'documents' ? $record->documentable : $record;
        if ($subject->getConnection()->getSchemaBuilder()->hasColumn($subject->getTable(), 'assigned_user_id')) {
            $subject->user_id = $this->adminUser->id;
            $subject->assigned_user_id = $this->restrictedUser->id;
            $subject->saveQuietly();
        }

        return $record;
    }

    #[DataProvider('endpoints')]
    public function testInvalidAndForeignSelectionsAreRejectedAsAWhole(string $route): void
    {
        $local = $this->record($route, $this->adminUser);
        $other = Models\Company::factory()->create([
            'account_id' => $route === 'users' ? Models\Account::factory()->create()->id : $this->account->id,
        ]);
        $foreign = $this->record($route, $this->adminUser, $other);
        $missing = $this->encodePrimaryKey($local->newQuery()->withTrashed()->max('id') + 1);

        $this->postBulk($route, $this->adminToken, 'archive', [])->assertUnprocessable()->assertJsonValidationErrors('ids');

        foreach ([$foreign->hashed_id, $missing, 'bad-hash', $local->id] as $badId) {
            // Failed invoice validation holds the duplicate-request lock for one second.
            $this->travel(2)->seconds();
            $this->withHeaders($this->apiHeaders($this->adminToken))
                ->postJson("/api/v1/{$route}/bulk", [
                    'action' => 'archive',
                    'ids' => [$local->hashed_id, $badId],
                ])->assertUnprocessable()->assertJsonValidationErrors($route === 'users' ? 'ids.1' : 'ids');

            $this->assertNotSoftDeleted($local);
            $this->assertNotSoftDeleted($foreign);
        }
    }

    private function grant(array $permissions): void
    {
        Models\CompanyUser::where('company_id', $this->company->id)
            ->where('user_id', $this->restrictedUser->id)
            ->update(['permissions' => json_encode($permissions)]);
    }

    private function grantPrerequisites(string $route): void
    {
        $this->grant(match ($route) {
            'invoices' => ['create_payment'],
            'designs' => ['create_all'],
            default => [],
        });
    }

    private function parameters(string $route, string $action): array
    {
        return match ($action) {
            'template' => ['template_id' => $this->record('designs', $this->adminUser)->hashed_id, 'send_email' => true],
            'assign_group' => ['group_settings_id' => $this->record('group_settings', $this->adminUser)->hashed_id],
            'assign_invoice' => ['entity' => 'invoice', 'entity_id' => $this->record('invoices', $this->adminUser)->hashed_id],
            'set_payment_link' => ['subscription_id' => $this->record('subscriptions', $this->adminUser)->hashed_id],
            'bulk_categorize' => ['category_id' => $this->record('expense_categories', $this->adminUser)->hashed_id],
            'set_tax_id' => ['tax_id' => 2],
            'increase_prices' => ['percentage_increase' => 5],
            'bulk_update' => match ($route) {
                'tasks' => ['column' => 'status_id', 'new_value' => $this->record('task_statuses', $this->adminUser)->hashed_id],
                'recurring_invoices' => ['column' => 'remaining_cycles', 'new_value' => '0'],
                default => ['column' => 'public_notes', 'new_value' => 'edited'],
            },
            default => [],
        };
    }

    private function expectedDenial(string $route, string $action): int
    {
        if (in_array($route, self::ADMIN_ONLY, true)) {
            // The API maps FormRequest authorization failures to 401.
            return 401;
        }

        // Special handlers explicitly reject the batch. Ordinary actions return an unchanged list.
        return match ($action) {
            'template', 'bulk_download', 'download', 'bulk_print', 'assign_group', 'bulk_update',
            'bulk_categorize', 'assign_invoice', 'invoice', 'convert_matched', 'set_tax_id',
            'increase_prices', 'update_prices', 'set_payment_link', 'convert', 'convert_to_invoice',
            'convert_to_project', 'convert_to_purchase_order' => 403,
            'email', 'send_email' => $route === 'invoices' ? 403 : 200,
            'clone' => $route === 'designs' ? 403 : 200,
            default => 200,
        };
    }

    private function assertDeniedWithoutEffects(string $route, string $action, array $records, array $extra, int $status): void
    {
        $context = "{$route}/{$action}";
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->postBulk($route, $this->restrictedToken, $action, $records, $extra);
        } finally {
            DB::disableQueryLog();
        }

        $this->assertSame($status, $response->getStatusCode(), $context.' '.substr($response->getContent(), 0, 350));
        if ($status === 200) {
            $response->assertJsonStructure(['data']);
        }

        $writes = array_filter(array_column(DB::getQueryLog(), 'query'), fn ($sql) =>
            preg_match('/^\s*(insert|update|delete|replace)\b/i', $sql)
        );
        $this->assertSame([], $writes, $context);
        Bus::assertNothingPlaced();
        Mail::assertNothingOutgoing();
        $this->assertFalse($response->headers->has('Content-Disposition'), $context);
        if ($route === 'documents') {
            foreach ($records as $record) {
                Storage::disk('local')->assertExists($record->url);
            }
        }
    }

    #[DataProvider('endpoints')]
    public function testEveryActionRejectsMixedPermissionsInEitherOrder(string $route): void
    {
        // Allow the prerequisite checks so the per-record checks must decide the result.
        $this->grantPrerequisites($route);
        $this->mock(BatchPdfService::class)->shouldNotReceive('render');
        $ownedFirst = $this->record($route, $this->restrictedUser);
        $denied = $this->record($route, $this->adminUser);
        $ownedLast = $this->record($route, $this->restrictedUser);

        foreach (['archive', 'delete', ...array_slice(self::ROUTES[$route], 1), 'restore'] as $action) {
            if ($action === 'restore') {
                foreach ([$ownedFirst, $denied, $ownedLast] as $record) {
                    $record->deleteQuietly();
                }
            }

            $extra = $this->parameters($route, $action);
            $status = $this->expectedDenial($route, $action);
            if ($action === 'convert_to_purchase_order') {
                // This conversion only accepts a single source.
                $this->assertDeniedWithoutEffects($route, $action, [$denied], $extra, 403);
                $this->assertDeniedWithoutEffects($route, $action, [$ownedFirst, $denied], $extra, 422);
                continue;
            }

            // A whereIn query need not preserve the requested order. Vary primary key order too.
            $this->assertDeniedWithoutEffects($route, $action, [$ownedFirst, $denied], $extra, $status);
            $this->assertDeniedWithoutEffects($route, $action, [$denied, $ownedLast], $extra, $status);
        }
    }

    private function readActions(string $route): array
    {
        return match ($route) {
            'invoices' => ['template', 'bulk_download', 'bulk_print', 'download'],
            'credits', 'quotes', 'purchase_orders' => ['template', 'bulk_download', 'bulk_print'],
            'documents' => ['download'],
            'clients', 'projects', 'expenses', 'payments', 'tasks' => ['template'],
            default => [],
        };
    }

    #[DataProvider('editableEndpoints')]
    public function testViewOnlyCannotMutateOtherUsersRecords(string $route): void
    {
        $this->grant(['view_all']);
        $records = [$this->record($route, $this->adminUser), $this->record($route, $this->adminUser)];
        $actions = ['archive', 'delete', ...array_slice(self::ROUTES[$route], 1), 'restore'];
        foreach (array_diff($actions, $this->readActions($route)) as $action) {
            if ($action === 'restore') {
                foreach ($records as $record) {
                    $record->deleteQuietly();
                }
            }
            $status = $this->expectedDenial($route, $action);
            if ($route === 'invoices' && in_array($action, ['auto_bill', 'mark_paid'], true)) {
                // Payment creation is checked before invoice editing.
                $status = 422;
            }

            $selection = $action === 'convert_to_purchase_order' ? [$records[0]] : $records;
            $this->assertDeniedWithoutEffects($route, $action, $selection, $this->parameters($route, $action), $status);
        }
    }

    public static function readEndpoints(): iterable
    {
        foreach (self::ROUTES as $route => $definition) {
            if (in_array('template', $definition, true) || $route === 'documents') {
                yield $route => [$route];
            }
        }
    }

    #[DataProvider('readEndpoints')]
    public function testViewOnlyCanProcessCompleteReadSelections(string $route): void
    {
        $this->grant(['view_all']);
        $records = [$this->record($route, $this->adminUser), $this->record($route, $this->adminUser)];
        $ids = collect($records)->pluck('id')->all();
        $hashes = collect($records)->pluck('hashed_id')->all();
        $class = self::ROUTES[$route][0];

        foreach ($this->readActions($route) as $action) {
            if ($action === 'bulk_print') {
                $this->mock(BatchPdfService::class)->shouldReceive('render')->once()
                    ->with($class, $ids, $this->company->db)->andReturn('pdf');
            }

            $response = $this->postBulk($route, $this->restrictedToken, $action, $records, $this->parameters($route, $action));
            $response->assertOk();

            if ($action === 'template') {
                Bus::assertDispatchedOnce(TemplateAction::class);
                Bus::assertDispatched(TemplateAction::class, fn ($job) => $job->ids === $hashes);
            } elseif ($action === 'bulk_print') {
                $response->assertDownload('print.pdf');
                $this->assertSame('pdf', $response->streamedContent());
            } elseif ($route === 'invoices' && $action === 'download') {
                $response->assertDownload();
            } else {
                Bus::assertDispatchedOnce(ZipEntity::class);
                Bus::assertDispatched(ZipEntity::class, fn ($job) =>
                    $job->entity_class === $class && $job->entity_ids->all() === $ids
                );
            }
        }
    }

    public function testAdminCannotPartiallyArchiveUsersOutsideCurrentCompany(): void
    {
        $other = Models\Company::factory()->create(['account_id' => $this->account->id]);
        $local = $this->record('users', $this->adminUser);
        $outside = $this->record('users', $this->adminUser, $other);

        foreach ([[$local, $outside], [$outside, $local]] as $selection) {
            $this->postBulk('users', $this->adminToken, 'archive', $selection)->assertOk()->assertJsonCount(0, 'data');
            $this->assertNotSoftDeleted($local);
            $this->assertNotSoftDeleted($outside);
        }
    }

    public function testPriceJobsRequireAdminEvenWhenAllInvoicesAreOwned(): void
    {
        $records = [
            $this->record('recurring_invoices', $this->restrictedUser),
            $this->record('recurring_invoices', $this->restrictedUser),
        ];
        foreach (['increase_prices', 'update_prices'] as $action) {
            Bus::fake();
            $extra = $this->parameters('recurring_invoices', $action);
            $this->assertDeniedWithoutEffects('recurring_invoices', $action, $records, $extra, 403);
            $this->postBulk('recurring_invoices', $this->adminToken, $action, $records, $extra)->assertOk();
            Bus::assertDispatchedOnce(UpdateRecurring::class);
            Bus::assertDispatched(UpdateRecurring::class, fn ($job) => $job->ids === collect($records)->pluck('id')->all());
        }
    }

    public function testMatrixMatchesEveryStaffBulkRouteAndAllowedAction(): void
    {
        // Bind the API user and company needed by the request rules.
        $this->postBulk('clients', $this->adminToken, 'archive', [])->assertUnprocessable();

        $registered = [];
        foreach ($this->app['router']->getRoutes() as $route) {
            if (!preg_match('#^api/v1/([^/]+)/bulk$#', $route->uri(), $matches) || !in_array('POST', $route->methods(), true)) {
                continue;
            }

            $name = $matches[1];
            $registered[] = $name;
            $this->assertArrayHasKey($name, self::ROUTES);
            $method = new \ReflectionMethod($route->getControllerClass(), $route->getActionMethod());
            $requestClass = $method->getParameters()[0]->getType()->getName();
            $rules = (new $requestClass())->rules()['action'];
            $rules = is_string($rules) ? explode('|', $rules) : $rules;
            $allowed = collect($rules)->first(fn ($rule) => str_starts_with((string) $rule, 'in:'));
            $this->assertNotNull($allowed, $name);
            $this->assertEqualsCanonicalizing(
                explode(',', substr($allowed, 3)),
                ['archive', 'restore', 'delete', ...array_slice(self::ROUTES[$name], 1)],
                $name,
            );
        }
        $this->assertEqualsCanonicalizing(array_keys(self::ROUTES), $registered);
    }

    public static function updates(): iterable
    {
        yield 'client notes' => ['clients', 'bulk_update', 'public_notes'];
        yield 'client group' => ['clients', 'assign_group', 'group_settings_id'];
        yield 'expense notes' => ['expenses', 'bulk_update', 'public_notes'];
        yield 'expense category' => ['expenses', 'bulk_categorize', 'category_id'];
        yield 'product taxes' => ['products', 'set_tax_id', 'tax_id'];
        yield 'task status' => ['tasks', 'bulk_update', 'status_id'];
        yield 'invoice payment link' => ['invoices', 'set_payment_link', 'subscription_id'];
        yield 'recurring payment link' => ['recurring_invoices', 'set_payment_link', 'subscription_id'];
        yield 'remaining cycles' => ['recurring_invoices', 'bulk_update', 'remaining_cycles'];
    }

    #[DataProvider('updates')]
    public function testAuthorizedUpdatesAffectBothRecords(string $route, string $action, string $column): void
    {
        foreach ([$this->adminToken, $this->restrictedToken] as $token) {
            $first = $this->record($route, $this->restrictedUser);
            $second = $this->record($route, $token === $this->adminToken ? $this->adminUser : $this->restrictedUser);
            $extra = $this->parameters($route, $action);
            $expected = $extra[$column] ?? $extra['new_value'];
            if (str_ends_with($column, '_id') && $column !== 'tax_id') {
                $expected = $this->decodePrimaryKey($expected);
            }

            $this->postBulk($route, $token, $action, [$first, $second], $extra)->assertOk();
            foreach ([$first, $second] as $record) {
                $this->assertEquals($expected, $record->refresh()->getAttribute($column));
            }
        }
    }

    #[DataProvider('endpoints')]
    public function testAuthorizedActionsCheckEverySelectedRecord(string $route): void
    {
        // Record actual policy decisions, including for handlers that return a list even on denial.
        $allowed = [];
        Gate::after(function ($user, $ability, $result, $arguments) use (&$allowed) {
            $subject = $arguments[0] ?? null;
            if ($result === true && $subject instanceof Model) {
                $allowed[$ability][get_class($subject)][$subject->id] = true;
            }
        });

        if (in_array($route, ['credits', 'purchase_orders'], true)) {
            // Single-file downloads construct the renderer directly.
            $renderer = $route === 'credits' ? \App\Services\Credit\GetCreditPdf::class : \App\Services\PurchaseOrder\GetPurchaseOrderPdf::class;
            \Mockery::mock('overload:'.$renderer)->shouldReceive('run')->andReturn('pdf');
        }

        if ($route === 'quotes') {
            // Project conversion creates tasks using the first active status.
            $this->record('task_statuses', $this->adminUser);
        }

        $tokens = [$this->adminToken];
        if (!in_array($route, self::ADMIN_ONLY, true)) {
            $tokens[] = $this->restrictedToken;
        }
        $this->grantPrerequisites($route);

        foreach ($tokens as $token) {
            foreach (['delete', ...array_slice(self::ROUTES[$route], 1)] as $action) {
                if (in_array($action, ['increase_prices', 'update_prices'], true)) {
                    continue; // Covered by testPriceJobsRequireAdminEvenWhenAllInvoicesAreOwned.
                }

                $records = [$this->record($route, $this->restrictedUser)];
                if ($action !== 'convert_to_purchase_order') {
                    $records[] = $token === $this->adminToken
                        ? $this->record($route, $this->adminUser)
                        : $this->assignedOrOwned($route);
                }
                if ($action === 'approve') {
                    $contact = Models\ClientContact::factory()->create([
                        'user_id' => $this->adminUser->id,
                        'company_id' => $this->company->id,
                        'client_id' => $this->client->id,
                    ]);
                    foreach ($records as $quote) {
                        Models\QuoteInvitation::factory()->create([
                            'user_id' => $quote->user_id,
                            'company_id' => $this->company->id,
                            'client_contact_id' => $contact->id,
                            'quote_id' => $quote->id,
                        ]);
                    }
                }
                if ($route === 'tasks' && $action === 'stop') {
                    foreach ($records as $task) {
                        $task->time_log = json_encode([[time() - 60, 0, '', true]]);
                        $task->is_running = true;
                        $task->saveQuietly();
                    }
                }
                if ($action === 'bulk_print') {
                    $this->mock(BatchPdfService::class)->shouldReceive('render')->once()->andReturn('pdf');
                }

                $extra = $this->parameters($route, $action);
                $ability = in_array($action, $this->readActions($route), true) ? 'view' : 'edit';
                $allowed = [];
                $response = $this->postBulk($route, $token, $action, $records, $extra);
                $this->assertSame(200, $response->getStatusCode(), "{$route}/{$action} ".substr($response->getContent(), 0, 350));
                foreach ($records as $record) {
                    $subject = $route === 'documents' && $ability === 'edit' ? $record->documentable : $record;
                    $this->assertTrue($allowed[$ability][get_class($subject)][$subject->id] ?? false, "{$route}/{$action} {$ability}");
                }
            }
        }
    }

    public function testUserBatchRequiresPasswordAndCannotIncludeSelfDeletion(): void
    {
        $other = $this->record('users', $this->adminUser);
        $this->withHeaders($this->apiHeaders($this->adminToken))
            ->postJson('/api/v1/users/bulk', [
                'action' => 'archive',
                'ids' => [$other->hashed_id],
            ])->assertStatus(412);

        $this->postBulk('users', $this->adminToken, 'delete', [$other, $this->adminUser])->assertStatus(401);
        $this->assertNotSoftDeleted($other);
        $this->assertNotSoftDeleted($this->adminUser);
    }

    public function testSystemTokenInvalidatesTheEntireSelection(): void
    {
        $editable = $this->record('tokens', $this->adminUser);
        $system = Models\CompanyToken::where('token', $this->adminToken)->firstOrFail();
        $this->postBulk('tokens', $this->adminToken, 'delete', [$editable, $system])
            ->assertUnprocessable()->assertJsonValidationErrors('ids');
        $this->assertNotSoftDeleted($editable);
        $this->assertNotSoftDeleted($system);
    }
}
