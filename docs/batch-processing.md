# Batch Processing (Redis Batch Buffer)

Bright's batch processing buffers **insert** and **update** operations from the query builder in Redis, then flushes them to the database in larger, efficient chunks. It is designed for high-throughput paths (campaign sends, message logging, metrics writes) where many small SQL statements would overwhelm the database.

Batch mode is **not** a replacement for Laravel's job queue async `get()` flow. It specifically targets `insert()` and `update()` on `Diviky\Bright\Database\Query\Builder` when async is enabled with the fourth argument `$batch = true`.

## Overview

| Aspect | Behavior |
|--------|----------|
| **What is buffered** | Query builder `insert()` and `update()` only |
| **What is not buffered** | `insertGetId()`, `delete()`, selects, and non-batch async queries |
| **Grouping** | One Redis list per connection + table + operation type (`insert` or `update`) |
| **Flush triggers** | Bucket length ≥ `max_size`, or oldest item age ≥ `max_wait_seconds` |
| **Persistence** | Redis lists + a registry set of active bucket keys |
| **Failure handling** | On DB error, claimed items are restored to the Redis list |

## Architecture

```
Application                          Redis                          Database
───────────                          ─────                          ────────
DB::table('logs')
  ->async(..., batch: true)
  ->insert([...])  ──►  RPUSH bucket key
                       SADD registry
                              │
                              ▼
                    ┌─────────────────────┐
                    │ FlushBatchBucket    │  (processor=job)
                    │ or bright:batch-    │  (processor=command)
                    │     process         │
                    └─────────┬───────────┘
                              │
                              ▼
                    BatchProcessor::flushBucket()
                      LRANGE + LTRIM (claim chunk)
                              │
              ┌───────────────┴───────────────┐
              ▼                               ▼
      InsertBatcher::execute()        UpdateBatcher::execute()
      (chunked INSERT)                (CASE WHEN bulk or per-row UPDATE)
```

### Source layout

| Class | Role |
|-------|------|
| `Database\Concerns\BatchAsync` | Detects batch async mode; builds insert/update payloads |
| `Database\BatchBuffer\RedisBatchBuffer` | Encodes payloads and pushes to Redis; schedules flush |
| `Database\BatchBuffer\RedisPipeline` | Redis list/registry operations (push, claim, restore, finalize) |
| `Database\BatchBuffer\BucketKey` | Builds and parses `{prefix}:{connection}:{table}:{type}` keys |
| `Database\BatchBuffer\BatchProcessor` | Claims a chunk, runs DB transaction, dispatches follow-up jobs |
| `Database\BatchBuffer\InsertBatcher` | Merges row payloads; normalizes columns; chunked `insert()` |
| `Database\BatchBuffer\UpdateBatcher` | Bulk `CASE WHEN` updates or individual updates with stored wheres |
| `Database\Jobs\FlushBatchBucket` | Queue job (`ShouldBeUnique` per bucket key) |
| `Console\Commands\BatchProcess` | Artisan sweep of registry when `processor` is `command` |

## Configuration

All settings live under `config('bright.async.batch')`, defined in `config/bright.php` and driven by environment variables.

| Key | Env variable | Default | Description |
|-----|--------------|---------|-------------|
| `redis_connection` | `DB_ASYNC_BATCH_REDIS` | `default` | Laravel Redis connection name |
| `key_prefix` | `DB_ASYNC_BATCH_PREFIX` | `bright:batch` | Prefix for per-bucket list keys |
| `registry_key` | `DB_ASYNC_BATCH_REGISTRY` | `bright:batch:registry` | Redis set of bucket keys with pending data |
| `max_size` | `DB_ASYNC_BATCH_MAX_SIZE` | `1000` | Flush when a bucket reaches this many queued payloads |
| `max_wait_seconds` | `DB_ASYNC_BATCH_MAX_WAIT` | `5` | Flush when the oldest payload in a bucket is at least this old |
| `processor` | `DB_ASYNC_BATCH_PROCESSOR` | `job` | `job` = dispatch `FlushBatchBucket`; `command` = rely on `bright:batch-process` |
| `flush_queue_connection` | `DB_ASYNC_CONNECTION` | queue default | Queue connection for flush jobs |
| `flush_queue` | `DB_ASYNC_QUEUE` | `sql` | Queue name for flush jobs |
| `command` | `DB_ASYNC_BATCH_COMMAND` | `bright:batch-process` | Artisan command name (for `processor=command`) |

Batch buffering also requires async to be enabled globally:

| Key | Env variable | Default |
|-----|--------------|---------|
| `bright.async.enable` | `DB_ASYNC_QUERY` | `false` |
| `bright.async.all` | `DB_ASYNC_QUERY_ALL` | `false` |

## Usage

### Enable batch async on a query

Pass `true` as the fourth argument to `async()`:

```php
use Illuminate\Support\Facades\DB;

// Single-row insert (buffered)
DB::table('message_logs')
    ->async(null, null, null, true)
    ->insert([
        'tenant_id' => $tenantId,
        'status' => 'queued',
        'created_at' => now(),
    ]);

// Bulk insert (buffered as one payload with multiple rows)
DB::table('message_logs')
    ->async('message-logs', 'sql', null, true)
    ->insert([
        ['tenant_id' => 1, 'status' => 'sent'],
        ['tenant_id' => 2, 'status' => 'sent'],
    ]);

// Update with simple equality where (eligible for CASE WHEN bulk update)
DB::table('campaigns')
    ->async(null, null, null, true)
    ->where('id', $campaignId)
    ->update(['status' => 'completed']);
```

`async()` only activates when `bright.async.enable` or `bright.async.all` is true. The builder stores `[$connection, $queue, $name, $batch]`; batch mode is on when `async[3]` is truthy.

### Return values in batch mode

- **`insert()`** returns `true` when the row was queued in Redis (not when it hit the database).
- **`update()`** returns `1` when the update payload was queued, `0` otherwise.

There is no synchronous confirmation that rows were written until the bucket is flushed.

### Processor modes

#### `job` (default)

On each `pushRow()`:

- If the bucket length reaches `max_size`, `FlushBatchBucket` is dispatched immediately.
- If the bucket length is `1` (first item), a delayed job is dispatched after `max_wait_seconds`.

After a partial flush, if items remain in the bucket, `BatchProcessor` dispatches another `FlushBatchBucket` job.

Run queue workers on the configured `flush_queue` (default `sql`):

```bash
php artisan queue:work --queue=sql
```

#### `command`

Set `DB_ASYNC_BATCH_PROCESSOR=command`. `RedisBatchBuffer` does **not** dispatch flush jobs; the host application must schedule the Artisan command:

```php
// routes/console.php or app schedule
use Diviky\Bright\Console\Commands\BatchProcess;

Schedule::command(BatchProcess::defaultCommandName())->everySecond();
```

Command options:

```bash
# Flush all eligible buckets in the registry
php artisan bright:batch-process

# Process one eligible bucket then exit
php artisan bright:batch-process --once

# Flush a specific bucket key
php artisan bright:batch-process --bucket="bright:batch:mysql:message_logs:insert"

# Override claim chunk size for this run
php artisan bright:batch-process --limit=500
```

A bucket is eligible when its length ≥ `max_size`, or when the head payload's `queued_at` timestamp is older than `max_wait_seconds`.

## Redis data model

### Bucket key format

```
{key_prefix}:{db_connection}:{table}:{type}
```

Example: `bright:batch:mysql:message_logs:insert`

`type` is `insert` or `update`.

### Payload shape

Each list entry is a JSON object. `RedisBatchBuffer` merges your payload with metadata:

```json
{
  "rows": [{"name": "a"}],
  "table": "message_logs",
  "type": "insert",
  "db_connection": "mysql",
  "queued_at": 1733740800
}
```

#### Insert payloads

Produced by `pushBatchRows('insert', …)`:

```php
[
    'rows' => [
        ['column' => 'value', ...],
        // one or many rows per queued item
    ],
]
```

`InsertBatcher` merges `rows` from all claimed payloads in a chunk, aligns missing columns to `null`, and inserts in sub-chunks of `max_size`.

#### Update payloads

Produced by `buildUpdateBatchPayload()`:

**Simple where** (single `Basic` where, column `=`, not an expression):

```php
[
    'values' => ['status' => 'done'],
    'where_column' => 'id',
    'where_value' => 42,
]
```

When every payload in a flush chunk shares the same `where_column` and has no complex `wheres`, `UpdateBatcher` emits one `UPDATE … SET col = CASE id WHEN ? THEN ? … END WHERE id IN (…)` statement.

**Complex where** (anything else on the builder):

```php
[
    'values' => ['status' => 'done'],
    'wheres' => [/* query builder where array */],
    'where_bindings' => [/* bound values */],
]
```

These are applied as individual `update()` calls per payload.

## Flush lifecycle

1. **Claim** — `RedisPipeline::claimChunk()` atomically reads up to `limit` items (default `max_size`) and removes them from the list.
2. **Execute** — `BatchProcessor` runs a single DB transaction on the target connection:
   - `insert` → `InsertBatcher::execute()`
   - `update` → `UpdateBatcher::execute()`
3. **Follow-up** — If items remain in the bucket, dispatch another `FlushBatchBucket` (when `processor` is `job`).
4. **Finalize** — If the bucket list is empty, remove the key from `registry_key`.
5. **Restore** — On any throwable during the transaction, raw list entries are pushed back and the registry is updated.

## Programmatic flush

Inject `BatchProcessor` to flush a bucket manually (tests, maintenance, custom workers):

```php
use Diviky\Bright\Database\BatchBuffer\BatchProcessor;
use Diviky\Bright\Database\BatchBuffer\BucketKey;

$processor = app(BatchProcessor::class);

$key = BucketKey::make('bright:batch', 'mysql', 'message_logs', 'insert');
$rowsProcessed = $processor->flushBucket($key);
```

## Operations and monitoring

Useful Redis keys:

- **Registry:** `SMEMBERS bright:batch:registry` — active bucket keys
- **Depth:** `LLEN bright:batch:{connection}:{table}:{type}` — pending payload count
- **Age:** first list element's `queued_at` field (see `RedisPipeline::headQueuedAt()`)

If buckets grow without flushing, verify:

1. `DB_ASYNC_QUERY` (or `DB_ASYNC_QUERY_ALL`) is enabled where inserts run
2. `processor=job` and workers listen on `DB_ASYNC_QUEUE`
3. Or `processor=command` and `bright:batch-process` is scheduled
4. Redis connection `DB_ASYNC_BATCH_REDIS` is reachable from app and workers

## Limitations and caveats

- **`insertGetId()`** always executes synchronously; it does not use the batch buffer. Do not rely on batched inserts when you need the new primary key in the same request.
- **`delete()`** is not batched through this system.
- **Batch async vs query async:** `async(..., true)` on `get()` / `chunk()` still uses the standard async query path (`QueryQueued` event). Only `insert` / `update` use Redis batching (and batch inserts skip `QueryQueued`; see package tests).
- **Uniqueness:** `FlushBatchBucket` is unique per bucket key for up to one hour to avoid duplicate concurrent flushes.
- **Ordering:** Payloads within a bucket are processed in FIFO order per claim chunk; concurrent writers across PHP processes are safe via Redis list operations.
- **Idempotency:** Application logic must tolerate at-least-once delivery if a failure occurs after commit but before Redis cleanup (rare; restore path handles pre-commit failures).

## Related documentation

- [Query Builder Extensions](query-builder-extensions.md) — `async()` API and batch flag
- [Database Concerns Overview](database-concerns-overview.md) — `BatchAsync` trait summary
- [Database Extensions Index](database-extensions-index.md) — full database feature index