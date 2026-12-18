<?php

declare(strict_types=1);

final class TupleMinHeap extends SplHeap
{
    protected function compare(mixed $value1, mixed $value2): int
    {
        return $value2[0] <=> $value1[0] ?: $value2[1] <=> $value1[1];
    }
}

$case = $argv[1] ?? '';

if ($case === '') {
    fwrite(STDERR, "Usage: php spl_bench.php <case>\n");
    exit(2);
}

$result = match ($case) {
    'fifo_array' => fifoArray(),
    'fifo_spl_queue' => fifoSplQueue(),
    'fifo_linked_list' => fifoLinkedList(),
    'heap_array' => heapArray(),
    'heap_spl_min' => heapSplMin(),
    'heap_tuple_spl' => heapTupleSpl(),
    'heap_packed_spl' => heapPackedSpl(),
    'heap_spl_max' => heapSplMax(),
    'priority_queue_array' => priorityQueueArray(),
    'priority_queue_spl' => priorityQueueSpl(),
    'priority_queue_flags' => priorityQueueSplFlags(),
    'priority_queue_duplicates' => priorityQueueSplDuplicates(),
    'stack_array' => stackArray(),
    'stack_spl_stack' => stackSplStack(),
    'array_php_access' => arrayAccessPhp(),
    'array_object_access' => arrayObjectAccess(),
    'array_php_iterate' => arrayIteratePhp(),
    'array_object_iterate' => arrayObjectIterate(),
    'array_iterator_iterate' => arrayIteratorIterate(),
    'object_map_array' => objectMapArray(),
    'object_map_spl' => objectMapSpl(),
    'object_map_weakmap' => objectMapWeakMap(),
    'fixed_array_php' => fixedArrayPhp(),
    'fixed_array_spl' => fixedArraySpl(),
    'fixed_convert_php' => fixedConvertPhp(),
    'fixed_convert_spl' => fixedConvertSpl(),
    'lookup_table_php' => lookupTablePhp(),
    'lookup_table_spl' => lookupTableSpl(),
    'temp_file_php' => tempFilePhp(),
    'temp_file_spl' => tempFileSpl(),
    'dir_walk_manual' => dirWalk(false),
    'dir_walk_spl' => dirWalk(true),
    default => throw new RuntimeException('Unknown case: ' . $case),
};

echo json_encode($result, JSON_UNESCAPED_SLASHES) . "\n";

/**
 * @return array<string, mixed>
 */
function fifoArray(): array
{
    $n = 200_000;
    $checksum = 0;
    $start = hrtime(true);
    $queue = [];
    $head = 0;
    $before = memory_get_usage(false);

    for ($i = 0; $i < $n; $i++) {
        $queue[] = $i;
    }

    for ($i = 0; $i < $n; $i++) {
        $checksum += $queue[$head++];
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('fifo_array', $n * 2, $elapsed, $before, $checksum);
}

/**
 * @return array<string, mixed>
 */
function fifoSplQueue(): array
{
    $n = 200_000;
    $checksum = 0;
    $start = hrtime(true);
    $queue = new SplQueue();
    $before = memory_get_usage(false);

    for ($i = 0; $i < $n; $i++) {
        $queue->enqueue($i);
    }

    while (!$queue->isEmpty()) {
        $checksum += $queue->dequeue();
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('fifo_spl_queue', $n * 2, $elapsed, $before, $checksum);
}

/**
 * @return array<string, mixed>
 */
function fifoLinkedList(): array
{
    $n = 200_000;
    $checksum = 0;
    $start = hrtime(true);
    $list = new SplDoublyLinkedList();
    $before = memory_get_usage(false);

    for ($i = 0; $i < $n; $i++) {
        $list->push($i);
    }

    while (!$list->isEmpty()) {
        $checksum += $list->shift();
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('fifo_linked_list', $n * 2, $elapsed, $before, $checksum);
}

/**
 * @return array<string, mixed>
 */
function heapArray(): array
{
    $n = 100_000;
    $heap = [];
    $checksum = 0;
    $start = hrtime(true);
    $before = memory_get_usage(false);

    for ($i = 0; $i < $n; $i++) {
        $value = ($i * 2654435761) & 0x7FFFFFFF;
        $heap[] = $value;
        $index = count($heap) - 1;

        while ($index > 0) {
            $parent = intdiv($index - 1, 2);

            if ($heap[$parent] <= $heap[$index]) {
                break;
            }

            $tmp = $heap[$parent];
            $heap[$parent] = $heap[$index];
            $heap[$index] = $tmp;
            $index = $parent;
        }
    }

    while ($heap !== []) {
        $last = array_pop($heap);

        if ($last === null || $heap === []) {
            if ($last !== null) {
                $checksum += $last;
            }
            break;
        }

        $checksum += $heap[0];
        $heap[0] = $last;
        $index = 0;
        $count = count($heap);

        while (true) {
            $left = $index * 2 + 1;
            if ($left >= $count) {
                break;
            }
            $right = $left + 1;
            $smallest = ($right < $count && $heap[$right] < $heap[$left]) ? $right : $left;

            if ($heap[$index] <= $heap[$smallest]) {
                break;
            }

            $tmp = $heap[$index];
            $heap[$index] = $heap[$smallest];
            $heap[$smallest] = $tmp;
            $index = $smallest;
        }
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('heap_array', $n * 2, $elapsed, $before, $checksum);
}

/**
 * @return array<string, mixed>
 */
function heapSplMin(): array
{
    $n = 100_000;
    $checksum = 0;
    $start = hrtime(true);
    $heap = new SplMinHeap();
    $before = memory_get_usage(false);

    for ($i = 0; $i < $n; $i++) {
        $heap->insert(($i * 2654435761) & 0x7FFFFFFF);
    }

    while (!$heap->isEmpty()) {
        $checksum += $heap->extract();
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('heap_spl_min', $n * 2, $elapsed, $before, $checksum);
}

/**
 * @return array<string, mixed>
 */
function priorityQueueArray(): array
{
    $n = 100_000;
    $items = [];
    $checksum = 0;
    $start = hrtime(true);
    $before = memory_get_usage(false);

    for ($i = 0; $i < $n; $i++) {
        $items[] = [($i * 2654435761) & 0x7FFFFFFF, $i];
    }

    usort($items, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
    $index = 0;

    while ($index < $n) {
        $checksum += $items[$index++][1];
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('priority_queue_array', $n, $elapsed, $before, $checksum);
}

/**
 * @return array<string, mixed>
 */
function priorityQueueSpl(): array
{
    $n = 100_000;
    $checksum = 0;
    $start = hrtime(true);
    $queue = new SplPriorityQueue();
    $before = memory_get_usage(false);

    for ($i = 0; $i < $n; $i++) {
        $queue->insert($i, - (($i * 2654435761) & 0x7FFFFFFF));
    }

    while (!$queue->isEmpty()) {
        $checksum += $queue->extract();
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('priority_queue_spl', $n * 2, $elapsed, $before, $checksum);
}

/**
 * @return list<object>
 */
function makeObjects(int $n): array
{
    $objects = [];

    for ($i = 0; $i < $n; $i++) {
        $object = new stdClass();
        $object->id = $i;
        $objects[] = $object;
    }

    return $objects;
}

/**
 * @return array<string, mixed>
 */
function objectMapArray(): array
{
    $n = 50_000;
    $objects = makeObjects($n);
    $checksum = 0;
    $before = memory_get_usage(false);
    $start = hrtime(true);
    $map = [];

    foreach ($objects as $object) {
        $map[spl_object_id($object)] = $object->id;
    }

    foreach ($objects as $object) {
        $checksum += $map[spl_object_id($object)] ?? 0;
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('object_map_array', $n * 2, $elapsed, $before, $checksum, count($map));
}

/**
 * @return array<string, mixed>
 */
function objectMapSpl(): array
{
    $n = 50_000;
    $objects = makeObjects($n);
    $checksum = 0;
    $before = memory_get_usage(false);
    $start = hrtime(true);
    $map = new SplObjectStorage();

    foreach ($objects as $object) {
        $map[$object] = (string) $object->id;
    }

    foreach ($objects as $object) {
        if (isset($map[$object])) {
            $checksum += (int) $map[$object];
        }
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('object_map_spl', $n * 2, $elapsed, $before, $checksum, count($map));
}

/**
 * @return array<string, mixed>
 */
function objectMapWeakMap(): array
{
    $n = 50_000;
    $objects = makeObjects($n);
    $checksum = 0;
    $before = memory_get_usage(false);
    $start = hrtime(true);
    $map = new WeakMap();

    foreach ($objects as $object) {
        $map[$object] = $object->id;
    }

    foreach ($objects as $object) {
        $checksum += $map[$object] ?? 0;
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('object_map_weakmap', $n * 2, $elapsed, $before, $checksum, count($map));
}

/**
 * @return array<string, mixed>
 */
function fixedArrayPhp(): array
{
    $n = 65_536;
    $checksum = 0;
    $before = memory_get_usage(false);
    $start = hrtime(true);
    $array = [];

    for ($i = 0; $i < $n; $i++) {
        $array[$i] = $i;
    }

    for ($i = 0; $i < $n; $i++) {
        $index = ($i * 7919) % $n;
        $checksum += $array[$index];
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('fixed_array_php', $n * 2, $elapsed, $before, $checksum);
}

/**
 * @return array<string, mixed>
 */
function fixedArraySpl(): array
{
    $n = 65_536;
    $checksum = 0;
    $before = memory_get_usage(false);
    $start = hrtime(true);
    $array = new SplFixedArray($n);

    for ($i = 0; $i < $n; $i++) {
        $array[$i] = $i;
    }

    for ($i = 0; $i < $n; $i++) {
        $index = ($i * 7919) % $n;
        $checksum += (int) $array[$index];
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('fixed_array_spl', $n * 2, $elapsed, $before, $checksum);
}

/**
 * @return array<string, mixed>
 */
function lookupTablePhp(): array
{
    $n = 4_096;
    $checksum = 0;
    $before = memory_get_usage(false);
    $start = hrtime(true);
    $table = [];

    for ($i = 0; $i < $n; $i++) {
        $table[$i] = ($i * 31) & 0xFFFF;
    }

    for ($i = 0; $i < 1_000_000; $i++) {
        $checksum += $table[($i * 7919) & ($n - 1)];
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('lookup_table_php', 1_008_192, $elapsed, $before, $checksum);
}

/**
 * @return array<string, mixed>
 */
function lookupTableSpl(): array
{
    $n = 4_096;
    $checksum = 0;
    $before = memory_get_usage(false);
    $start = hrtime(true);
    $table = new SplFixedArray($n);

    for ($i = 0; $i < $n; $i++) {
        $table[$i] = ($i * 31) & 0xFFFF;
    }

    for ($i = 0; $i < 1_000_000; $i++) {
        $checksum += (int) $table[($i * 7919) & ($n - 1)];
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('lookup_table_spl', 1_008_192, $elapsed, $before, $checksum);
}

/**
 * @return array<string, mixed>
 */
function heapTupleSpl(): array
{
    $n = 50_000;
    $checksum = 0;
    $start = hrtime(true);
    $before = memory_get_usage(false);
    $heap = new TupleMinHeap();

    for ($i = 0; $i < $n; $i++) {
        $heap->insert([($i * 2654435761) & 0x7FFFFFFF, $i]);
    }

    $populated = memory_get_usage(false) - $before;

    while (!$heap->isEmpty()) {
        $item = $heap->extract();
        $checksum += $item[1];
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('heap_tuple_spl', $n * 2, $elapsed, $before, $checksum, null, $populated);
}

/**
 * @return array<string, mixed>
 */
function heapPackedSpl(): array
{
    $n = 50_000;
    $checksum = 0;
    $start = hrtime(true);
    $before = memory_get_usage(false);
    $heap = new SplMinHeap();

    for ($i = 0; $i < $n; $i++) {
        $time = ($i * 2654435761) & 0x7FFFFFFF;
        $heap->insert(($time << 20) | ($i & 0xFFFFF));
    }

    $populated = memory_get_usage(false) - $before;

    while (!$heap->isEmpty()) {
        $checksum += $heap->extract() & 0xFFFFF;
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('heap_packed_spl', $n * 2, $elapsed, $before, $checksum, null, $populated);
}

/**
 * @return array<string, mixed>
 */
function heapSplMax(): array
{
    $n = 100_000;
    $checksum = 0;
    $start = hrtime(true);
    $ghost = null;
    $heap = new SplMaxHeap();
    $before = memory_get_usage(false);

    for ($i = 0; $i < $n; $i++) {
        $heap->insert(($i * 2654435761) & 0x7FFFFFFF);
    }

    $populated = memory_get_usage(false) - $before;

    while (!$heap->isEmpty()) {
        $checksum += $heap->extract();
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('heap_spl_max', $n * 2, $elapsed, $before, $checksum, null, $populated);
}

/**
 * @return array<string, mixed>
 */
function priorityQueueSplFlags(): array
{
    $n = 50_000;
    $checksum = 0;
    $start = hrtime(true);
    $before = memory_get_usage(false);
    $queue = new SplPriorityQueue();
    $queue->setExtractFlags(SplPriorityQueue::EXTR_BOTH);

    for ($i = 0; $i < $n; $i++) {
        $queue->insert($i, - (($i * 2654435761) & 0x7FFFFFFF));
    }

    $populated = memory_get_usage(false) - $before;

    while (!$queue->isEmpty()) {
        $item = $queue->extract();
        $checksum += $item['data'];
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('priority_queue_flags', $n * 2, $elapsed, $before, $checksum, null, $populated);
}

/**
 * @return array<string, mixed>
 */
function priorityQueueSplDuplicates(): array
{
    $n = 100_000;
    $checksum = 0;
    $start = hrtime(true);
    $before = memory_get_usage(false);
    $queue = new SplPriorityQueue();

    for ($i = 0; $i < $n; $i++) {
        $queue->insert($i, 1);
    }

    $populated = memory_get_usage(false) - $before;
    $position = 0;

    while (!$queue->isEmpty()) {
        $checksum += $queue->extract() * ($position++ & 0xFF);
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('priority_queue_duplicates', $n * 2, $elapsed, $before, $checksum, null, $populated);
}

/**
 * @return array<string, mixed>
 */
function stackArray(): array
{
    $n = 200_000;
    $checksum = 0;
    $start = hrtime(true);
    $before = memory_get_usage(false);
    $stack = [];

    for ($i = 0; $i < $n; $i++) {
        $stack[] = $i;
    }

    $populated = memory_get_usage(false) - $before;

    while ($stack !== []) {
        $checksum += array_pop($stack);
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('stack_array', $n * 2, $elapsed, $before, $checksum, null, $populated);
}

/**
 * @return array<string, mixed>
 */
function stackSplStack(): array
{
    $n = 200_000;
    $checksum = 0;
    $start = hrtime(true);
    $before = memory_get_usage(false);
    $stack = new SplStack();

    for ($i = 0; $i < $n; $i++) {
        $stack->push($i);
    }

    $populated = memory_get_usage(false) - $before;

    while (!$stack->isEmpty()) {
        $checksum += $stack->pop();
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('stack_spl_stack', $n * 2, $elapsed, $before, $checksum, null, $populated);
}

/**
 * @return array<string, mixed>
 */
function arrayAccessPhp(): array
{
    $n = 100_000;
    $checksum = 0;
    $before = memory_get_usage(false);
    $start = hrtime(true);
    $array = [];

    for ($i = 0; $i < 1_000; $i++) {
        $array['key_' . $i] = $i;
    }

    for ($i = 0; $i < $n; $i++) {
        $key = 'key_' . ($i % 1_000);
        $array[$key] = ($array[$key] ?? 0) + 1;
        $checksum += $array[$key];
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('array_php_access', $n, $elapsed, $before, $checksum);
}

/**
 * @return array<string, mixed>
 */
function arrayObjectAccess(): array
{
    $n = 100_000;
    $checksum = 0;
    $before = memory_get_usage(false);
    $start = hrtime(true);
    $array = new ArrayObject();

    for ($i = 0; $i < 1_000; $i++) {
        $array['key_' . $i] = $i;
    }

    for ($i = 0; $i < $n; $i++) {
        $key = 'key_' . ($i % 1_000);
        $array[$key] = ($array[$key] ?? 0) + 1;
        $checksum += $array[$key];
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('array_object_access', $n, $elapsed, $before, $checksum);
}

/**
 * @return array<string, mixed>
 */
function arrayIteratePhp(): array
{
    $n = 50_000;
    $array = [];
    $start = hrtime(true);
    $before = memory_get_usage(false);

    for ($i = 0; $i < $n; $i++) {
        $array[] = $i;
    }

    $populated = memory_get_usage(false) - $before;
    $checksum = 0;

    for ($round = 0; $round < 4; $round++) {
        foreach ($array as $value) {
            $checksum += $value;
        }
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('array_php_iterate', $n * 5, $elapsed, $before, $checksum, null, $populated);
}

/**
 * @return array<string, mixed>
 */
function arrayObjectIterate(): array
{
    $n = 50_000;
    $array = new ArrayObject();
    $start = hrtime(true);
    $before = memory_get_usage(false);

    for ($i = 0; $i < $n; $i++) {
        $array[] = $i;
    }

    $populated = memory_get_usage(false) - $before;
    $checksum = 0;

    for ($round = 0; $round < 4; $round++) {
        foreach ($array as $value) {
            $checksum += $value;
        }
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('array_object_iterate', $n * 5, $elapsed, $before, $checksum, null, $populated);
}

/**
 * @return array<string, mixed>
 */
function arrayIteratorIterate(): array
{
    $n = 50_000;
    $source = range(0, $n - 1);
    $checksum = 0;
    $before = memory_get_usage(false);
    $start = hrtime(true);
    $iterator = new ArrayIterator($source);
    $populated = memory_get_usage(false) - $before;

    for ($round = 0; $round < 4; $round++) {
        $iterator->rewind();

        while ($iterator->valid()) {
            $checksum += $iterator->current();
            $iterator->next();
        }
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('array_iterator_iterate', $n * 4, $elapsed, $before, $checksum, null, $populated);
}

/**
 * @return array<string, mixed>
 */
function fixedConvertPhp(): array
{
    $n = 65_536;
    $source = range(0, $n - 1);
    $checksum = 0;
    $before = memory_get_usage(false);
    $start = hrtime(true);
    $copy = [];

    foreach ($source as $value) {
        $copy[] = $value;
    }

    for ($i = 0; $i < $n; $i += 256) {
        $checksum += $copy[$i];
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('fixed_convert_php', $n + 256, $elapsed, $before, $checksum, null, $n * 16);
}

/**
 * @return array<string, mixed>
 */
function fixedConvertSpl(): array
{
    $n = 65_536;
    $source = range(0, $n - 1);
    $checksum = 0;
    $before = memory_get_usage(false);
    $start = hrtime(true);
    $fixed = SplFixedArray::fromArray($source);
    $copy = $fixed->toArray();

    for ($i = 0; $i < $n; $i += 256) {
        $checksum += $copy[$i];
    }

    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('fixed_convert_spl', $n + 256, $elapsed, $before, $checksum, null, $n * 16);
}

/**
 * @return array<string, mixed>
 */
function tempFilePhp(): array
{
    $lines = 50_000;
    $checksum = 0;
    $before = memory_get_usage(false);
    $start = hrtime(true);
    $file = fopen('php://temp', 'w+b');

    if ($file === false) {
        throw new RuntimeException('Unable to open php://temp');
    }

    for ($i = 0; $i < $lines; $i++) {
        fwrite($file, 'line-' . $i . "\n");
    }

    rewind($file);

    while (($line = fgets($file)) !== false) {
        $checksum += strlen($line);
    }

    fclose($file);
    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('temp_file_php', $lines * 2, $elapsed, $before, $checksum);
}

/**
 * @return array<string, mixed>
 */
function tempFileSpl(): array
{
    $lines = 50_000;
    $checksum = 0;
    $before = memory_get_usage(false);
    $start = hrtime(true);
    $file = new SplTempFileObject();

    for ($i = 0; $i < $lines; $i++) {
        $file->fwrite('line-' . $i . "\n");
    }

    $file->rewind();

    while (!$file->eof()) {
        $line = $file->fgets();

        if ($line !== '') {
            $checksum += strlen($line);
        }
    }

    unset($file);
    $elapsed = (hrtime(true) - $start) / 1e9;

    return result('temp_file_spl', $lines * 2, $elapsed, $before, $checksum);
}

/**
 * @return array<string, mixed>
 */
function dirWalk(bool $spl): array
{
    $root = sys_get_temp_dir() . '/spl-bench-' . getmypid();

    if (is_dir($root)) {
        removeTree($root);
    }

    for ($d = 0; $d < 10; $d++) {
        $dir = $root . '/dir_' . $d;

        for ($s = 0; $s < 4; $s++) {
            $sub = $dir . '/sub_' . $s;
            mkdir($sub, 0777, true);

            for ($f = 0; $f < 25; $f++) {
                touch($sub . '/file_' . $f . '.php');
            }
        }
    }

    $rounds = 10;
    $checksum = 0;
    $before = memory_get_usage(false);
    $start = hrtime(true);

    for ($r = 0; $r < $rounds; $r++) {
        $checksum += $spl ? walkSpl($root) : walkManual($root);
    }

    $elapsed = (hrtime(true) - $start) / 1e9;
    removeTree($root);

    return result($spl ? 'dir_walk_spl' : 'dir_walk_manual', 1_000 * $rounds, $elapsed, $before, $checksum);
}

function walkSpl(string $root): int
{
    $count = 0;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    );

    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && $file->isFile()) {
            $count++;
        }
    }

    return $count;
}

function walkManual(string $root): int
{
    $count = 0;
    $stack = [$root];

    while ($stack !== []) {
        $dir = array_pop($stack);
        $entries = scandir($dir);

        if ($entries === false) {
            continue;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;

            if (is_dir($path)) {
                $stack[] = $path;
            } else {
                $count++;
            }
        }
    }

    return $count;
}

function removeTree(string $path): void
{
    if (!is_dir($path)) {
        @unlink($path);
        return;
    }

    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $child = $path . '/' . $entry;

        if (is_dir($child) && !is_link($child)) {
            removeTree($child);
        } else {
            @unlink($child);
        }
    }

    @rmdir($path);
}

/**
 * @return array<string, mixed>
 */
function result(
    string $case,
    int $ops,
    float $seconds,
    int $before,
    int $checksum,
    ?int $count = null,
    ?int $populatedDelta = null,
): array {
    $after = memory_get_usage(false);
    $peak = memory_get_peak_usage(true);

    return [
        'case' => $case,
        'ops' => $ops,
        'seconds' => round($seconds, 6),
        'ops_per_sec' => round($ops / max($seconds, PHP_FLOAT_EPSILON), 2),
        'mem_delta_bytes' => $after - $before,
        'mem_populated_delta_bytes' => $populatedDelta,
        'peak_bytes' => $peak,
        'checksum' => $checksum,
        'count' => $count,
    ];
}
