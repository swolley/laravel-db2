<?php

namespace Tests\Unit;

use Easi\DB2\Database\DB2Connection;
use Easi\DB2\Database\Schema\Blueprint;
use Illuminate\Support\Fluent;
use Tests\Unit\Helpers\FakePDO;

/**
 * @param array<string, mixed> $config
 */
function reorgTestConnection(string $driver = 'db2_expressc_odbc', array $config = []): DB2Connection
{
    $connection = new DB2Connection(new FakePDO(), 'TESTDB', $config['prefix'] ?? '', array_merge([
        'driver' => $driver,
        'schema' => 'test',
    ], $config));

    $connection->useDefaultSchemaGrammar();

    return $connection;
}

describe('drop column on Db2 LUW', function () {
    it('reorganises the table after a dropped column', function () {
        $blueprint = new Blueprint(reorgTestConnection(), 'products', function (Blueprint $table) {
            $table->dropColumn('sku');
        });

        expect($blueprint->toSql())->toBe([
            'alter table products drop sku',
            "CALL SYSPROC.ADMIN_CMD('REORG TABLE products')",
        ]);
    });

    it('reorganises once after a drop of several columns', function () {
        $blueprint = new Blueprint(reorgTestConnection(), 'products', function (Blueprint $table) {
            $table->dropColumn(['sku', 'price']);
        });

        expect($blueprint->toSql())->toBe([
            'alter table products drop sku drop price',
            "CALL SYSPROC.ADMIN_CMD('REORG TABLE products')",
        ]);
    });

    it('reorganises once after consecutive drops of a blueprint', function () {
        $blueprint = new Blueprint(reorgTestConnection(), 'orders', function (Blueprint $table) {
            $table->dropColumn('note');
            $table->dropTimestamps();
            $table->dropSoftDeletes();
        });

        expect($blueprint->toSql())->toBe([
            'alter table orders drop note',
            'alter table orders drop created_at drop updated_at',
            'alter table orders drop deleted_at',
            "CALL SYSPROC.ADMIN_CMD('REORG TABLE orders')",
        ]);
    });

    it('reorganises before a command of another kind runs on the table', function () {
        $blueprint = new Blueprint(reorgTestConnection(), 'orders', function (Blueprint $table) {
            $table->dropColumn('note');
            $table->index('total');
            $table->string('channel')->nullable();
            $table->dropColumn('legacy_total');
        });

        expect($blueprint->toSql())->toBe([
            'alter table orders drop note',
            "CALL SYSPROC.ADMIN_CMD('REORG TABLE orders')",
            'create index orders_total_index on orders(total)',
            'alter table orders add column channel varchar(255)',
            'alter table orders drop legacy_total',
            "CALL SYSPROC.ADMIN_CMD('REORG TABLE orders')",
        ]);
    });

    it('drops the indexes between the drops of a run and reorganises once after its last drop', function () {
        $blueprint = new Blueprint(reorgTestConnection(), 'orders', function (Blueprint $table) {
            $table->dropIndex('orders_note_idx');
            $table->dropColumn('note');
            $table->dropIndex('orders_locked_at_idx');
            $table->dropColumn('locked_at');
            $table->dropIndex('orders_shipped_at_idx');
            $table->dropColumn('shipped_at');
        });

        expect($blueprint->toSql())->toBe([
            'drop index orders_note_idx',
            'alter table orders drop note',
            'drop index orders_locked_at_idx',
            'alter table orders drop locked_at',
            'drop index orders_shipped_at_idx',
            'alter table orders drop shipped_at',
            "CALL SYSPROC.ADMIN_CMD('REORG TABLE orders')",
        ]);
    });

    it('reorganises before an index dropped after the last drop of a run', function () {
        $blueprint = new Blueprint(reorgTestConnection(), 'orders', function (Blueprint $table) {
            $table->dropColumn('note');
            $table->dropIndex('orders_total_idx');
            $table->index('channel');
        });

        expect($blueprint->toSql())->toBe([
            'alter table orders drop note',
            "CALL SYSPROC.ADMIN_CMD('REORG TABLE orders')",
            'drop index orders_total_idx',
            'create index orders_channel_index on orders(channel)',
        ]);
    });

    it('names the table in the REORG as the alter names it', function (array $config, string $table, string $alter, string $reorg) {
        $blueprint = new Blueprint(reorgTestConnection('db2_expressc_odbc', $config), $table, function (Blueprint $table) {
            $table->dropColumn('sku');
        });

        expect($blueprint->toSql())->toBe([$alter, $reorg]);
    })->with([
        'qualified' => [[], 'inventory.products', 'alter table inventory.products drop sku', "CALL SYSPROC.ADMIN_CMD('REORG TABLE inventory.products')"],
        'prefixed' => [['prefix' => 'shop_'], 'products', 'alter table shop_products drop sku', "CALL SYSPROC.ADMIN_CMD('REORG TABLE shop_products')"],
        'reserved word' => [['quote_reserved_words' => true], 'cache', 'alter table "CACHE" drop sku', "CALL SYSPROC.ADMIN_CMD('REORG TABLE \"CACHE\"')"],
    ]);

    it('escapes a quote of the table name inside the ADMIN_CMD string', function () {
        $connection = reorgTestConnection();
        $blueprint = new Blueprint($connection, "products'", function (Blueprint $table) {
            $table->dropColumn('sku');
        });

        expect($connection->getSchemaGrammar()->compileReorgTable($blueprint))
            ->toBe("CALL SYSPROC.ADMIN_CMD('REORG TABLE products''')");
    });

    it('reorganises a drop compiled outside a blueprint run', function () {
        $connection = reorgTestConnection();
        $blueprint = new Blueprint($connection, 'products');
        $command = new Fluent(['name' => 'dropColumn', 'columns' => ['sku']]);

        expect($connection->getSchemaGrammar()->compileDropColumn($blueprint, $command))->toBe([
            'alter table products drop sku',
            "CALL SYSPROC.ADMIN_CMD('REORG TABLE products')",
        ]);
    });

    it('keeps the single statement on IBM i and z/OS', function (string $driver) {
        $blueprint = new Blueprint(reorgTestConnection($driver), 'products', function (Blueprint $table) {
            $table->dropColumn('sku');
            $table->dropTimestamps();
        });

        expect($blueprint->toSql())->toBe([
            'alter table products drop sku',
            'alter table products drop created_at drop updated_at',
        ]);
    })->with(['db2_ibmi_odbc', 'db2_ibmi_ibm', 'db2_zos_odbc']);

    it('runs the REORG on the connection after the drop', function () {
        $connection = reorgTestConnection();
        $pdo = $connection->getPdo();

        (new Blueprint($connection, 'products', function (Blueprint $table) {
            $table->dropColumn('sku');
        }))->build();

        expect(array_slice($pdo->preparedQueries, -2))->toBe([
            'alter table products drop sku',
            "CALL SYSPROC.ADMIN_CMD('REORG TABLE products')",
        ]);
    });
});
