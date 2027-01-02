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

namespace App\Import\Transformer\Harvest;

use App\Import\Harvest\Entity;
use App\Import\ImportException;
use App\Import\Transformer\BaseTransformer;
use App\Models\Client;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\Quote;
use App\Models\Task;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Turns a record of App\Import\Harvest\CsvTransformer into the data to save.
 */
class RecordTransformer extends BaseTransformer
{
    protected bool $has_decimal_point = true;

    /** @var array<string, array<string, int>> */
    private array $ids = [];

    /** @var array<string, bool>|null */
    private ?array $existing = null;

    public function transform($record)
    {
        $data = $record['payload'];

        foreach ($record['references'] as $path => $reference) {
            $data[$path] = $path === 'category_id'
                ? $this->getExpenseCategoryId($reference['name'])
                : $this->getIds($reference['entity'])[$reference['key']] ?? null;
        }

        foreach (['client_id' => 'Client', 'project_id' => 'Project'] as $field => $name) {
            if (array_key_exists($field, $data) && ! $data[$field]) {
                throw new ImportException("{$name} not found");
            }
        }

        if (isset($data['country_code'])) {
            $data['country_id'] = $this->getCountryId($data['country_code']);
        }

        if (isset($data['time_log'])) {
            $data['time_log'] = json_encode($data['time_log']);
            $data['assigned_user_id'] ??= $this->getIds('users')[mb_strtolower($data['custom_value2'] ?? '')] ?? null;
            $data['archived'] = $record['invoiced'];
            $this->checkNew(Task::class, $data, ['project_id', 'time_log', 'description', 'custom_value2']);
        }

        if (isset($data['amount'])) {
            $this->checkNew(Expense::class, $data, ['date', 'amount', 'client_id', 'project_id', 'private_notes', 'custom_value1']);
        }

        if (isset($record['row'])) {
            $total = $record['row']['invoice amount'] ?? $record['row']['estimate amount'] ?? throw new ImportException('No Estimate Amount');
            $this->checkCurrency($data['client_id'], substr($record['row']['currency'] ?? '', -3));
            $data = $this->moveTaxes($data);
            $data = $this->matchTotal($data, $this->getFloat(['total' => $total], 'total'));
            $data['status_id'] = match (true) {
                $record['actions'] === ['approve'] => Quote::STATUS_APPROVED,
                ! empty($record['row']['declined date']) => Quote::STATUS_REJECTED,
                default => Invoice::STATUS_SENT,
            };
        }

        return $data;
    }

    /** The ids of an entity, by the keys CsvTransformer gives its records */
    public function getIds(string $entity): array
    {
        return $this->ids[$entity] ??= match ($entity) {
            Entity::Clients->value => $this->getCompanyRecords(Client::class)
                ->mapWithKeys(fn(Client $client) => [$this->getKey($client->name) => $client->id])->all(),
            Entity::Projects->value => $this->getCompanyRecords(Project::class, ['client'])
                ->mapWithKeys(fn(Project $project) => [$this->getKey($project->client?->name).'|'.$this->getKey($project->name) => $project->id])->all(),
            Entity::Users->value => $this->company->users
                ->flatMap(fn($user) => [$this->getKey($user->email) => $user->id, $this->getKey("{$user->first_name} {$user->last_name}") => $user->id])->all(),
            default => [],
        };
    }

    /** Time and expenses have no number, compare them with what was there before the import */
    private function checkNew(string $model, array $data, array $fields): void
    {
        $get_key = fn(array $record) => implode('|', array_map(
            /** Time can be invoiced in Harvest between two imports, leave out if it is billable */
            fn($field) => is_numeric($record[$field] ?? '') ? (float) $record[$field] : preg_replace('/,(true|false)]]$/', '', trim($record[$field] ?? '')),
            $fields
        ));

        $this->existing ??= $model::withTrashed()->where('company_id', $this->company->id)->where('is_deleted', false)
            ->toBase()->get($fields)->mapWithKeys(fn($record) => [$get_key((array) $record) => true])->all();

        if (isset($this->existing[$get_key($data)])) {
            throw new ImportException(class_basename($model).' already exists');
        }
    }

    /** Harvest adds the tax to the total, when all lines have the same one that is a tax of the invoice */
    private function moveTaxes(array $data): array
    {
        $keys = ['tax_name1', 'tax_rate1', 'tax_name2', 'tax_rate2'];
        $taxes = array_map(fn($line_item) => Arr::only($line_item, $keys), $data['line_items'] ?? []);

        if (! $taxes || array_filter($taxes, fn($tax) => $tax != $taxes[0])) {
            return $data;
        }

        $data['line_items'] = array_map(fn($line_item) => Arr::except($line_item, $keys), $data['line_items']);

        return array_merge($data, $taxes[0]);
    }

    private function getCompanyRecords(string $model, array $with = []): Collection
    {
        return $model::query()->where('company_id', $this->company->id)->where('is_deleted', false)->with($with)->get()->toBase();
    }

    private function getKey(?string $value): string
    {
        return mb_strtolower(trim($value ?? ''));
    }
}
