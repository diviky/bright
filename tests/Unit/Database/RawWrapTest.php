<?php

declare(strict_types=1);

use Diviky\Bright\Database\Concerns\Raw;
use Diviky\Bright\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(TestCase::class)->group('database');

it('does not corrupt laravel reserved alias columns when wrapping compiled subqueries', function () {
    $innerSql = 'select count(*) from "comments" as "laravel_reserved_0" where "comments"."id" = laravel_reserved_0."reply_id"';

    $builder = new class($innerSql)
    {
        use Raw {
            wrap as public wrapSql;
        }

        public function __construct(private string $sql) {}

        public $grammar;

        public function test(): string
        {
            $this->grammar = DB::connection()->getQueryGrammar();

            return $this->wrapSql($this->sql);
        }
    };

    expect($builder->test())->toBe($innerSql);
});

it('allows withCount on a self-referential relationship', function () {
    Schema::create('threaded_comments', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('reply_id')->nullable();
        $table->string('body');
    });

    DB::table('threaded_comments')->insert([
        ['id' => 1, 'reply_id' => null, 'body' => 'parent'],
        ['id' => 2, 'reply_id' => 1, 'body' => 'child'],
    ]);

    $parent = new class extends Model
    {
        protected $table = 'threaded_comments';

        public function replies(): HasMany
        {
            return $this->hasMany(self::class, 'reply_id', 'id');
        }
    };

    $rows = $parent::query()->withCount('replies')->orderBy('id')->get();

    expect($rows[0]->replies_count)->toBe(1);
    expect($rows[1]->replies_count)->toBe(0);
});
