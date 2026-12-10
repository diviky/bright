<?php

declare(strict_types=1);

use Diviky\Bright\Database\PostgresConnection;
use Diviky\Bright\Tests\TestCase;

uses(TestCase::class)->group('database');

it('qualifies unmatched tables on routed package connections with the default schema', function () {
    config([
        'database.default' => 'pgsql',
        'database.connections.pgsql.database' => 'airo',
    ]);

    $connection = new PostgresConnection(new stdClass, 'airo_blog', '', [
        'driver' => 'pgsql',
    ]);

    expect($connection->getQueryGrammar()->wrapTable('tags'))->toBe('"airo"."tags"');
});

it('does not qualify tables on standalone postgres databases', function () {
    config([
        'database.default' => 'pgsql',
        'database.connections.pgsql.database' => 'airo',
    ]);

    $connection = new PostgresConnection(new stdClass, 'nightowl', '', [
        'driver' => 'pgsql',
    ]);

    expect($connection->getQueryGrammar()->wrapTable('migrations'))->toBe('"migrations"');
});
