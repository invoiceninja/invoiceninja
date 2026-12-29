<?php
declare(strict_types=1);

use Elastic\Migrations\Facades\Index;
use Elastic\Migrations\MigrationInterface;
use Elastic\Elasticsearch\ClientBuilder;
use function Elastic\Migrations\prefix_index_name;

final class AddIsOptionalToLineItems implements MigrationInterface
{
    /**
     * @var string[]
     */
    private const INDICES = [
        'invoices',
        'quotes',
        'credits',
        'recurring_invoices',
        'purchase_orders',
    ];

    /**
     * Add is_optional to the existing nested mappings without rebuilding them.
     */
    public function up(): void
    {
        $client = ClientBuilder::fromConfig(
            config('elastic.client.connections.default')
        );

        foreach (self::INDICES as $index) {
            $prefixed_index = prefix_index_name($index);
            $mapping = $client->indices()
                ->getMapping(['index' => $prefixed_index])
                ->asArray();

            $line_items = $mapping[$prefixed_index]['mappings']['properties']['line_items'] ?? null;

            // An existing mapping with properties but no explicit type is an object.
            $line_items_type = $line_items === null
                ? 'nested'
                : ($line_items['type'] ?? 'object');

            Index::putMappingRaw($index, [
                'properties' => [
                    'line_items' => [
                        'type' => $line_items_type,
                        'properties' => [
                            'is_optional' => ['type' => 'boolean'],
                        ],
                    ],
                ],
            ]);
        }
    }

    /**
     * Elasticsearch cannot remove a mapped field in place.
     */
    public function down(): void
    {
        //
    }
}
