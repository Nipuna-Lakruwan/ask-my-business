<?php
/** php tests/accuracy.php practice|exam   Compares answers with hand-written SQL. */
require __DIR__ . '/../bin/bootstrap.php';
$set = $argv[1] ?? 'practice';
$admin = connect(getenv('SHOP_DB_USER'), getenv('SHOP_DB_PASSWORD'));
$norm = fn ($v) => is_numeric($v) ? number_format((float) $v, 2, '.', '') : trim((string) $v);

/** True when the answer has the same rows as the reference. Extra columns are fine, missing or wrong values are not. */
$same = function (array $want, array $got) use ($norm): bool {
    if (count($want) !== count($got) || !$want) {
        return !$want && !$got;
    }
    $map = [];
    foreach (array_keys($want[0]) as $w) {
        $a = array_map($norm, array_column($want, $w));
        sort($a);
        foreach (array_keys($got[0]) as $g) {
            $b = array_map($norm, array_column($got, $g));
            sort($b);
            if ($a === $b && !in_array($g, $map, true)) {
                $map[$w] = $g;
                break;
            }
        }
        if (!isset($map[$w])) {
            return false;
        }
    }
    $rows = function (array $data, array $cols) use ($norm): array {
        $out = array_map(fn ($r) => implode('|', array_map(fn ($c) => $norm($r[$c]), $cols)), $data);
        sort($out);
        return $out;
    };
    return $rows($want, array_keys($map)) === $rows($got, array_values($map));
};

$ai = assistant();
$right = ['answer' => 0, 'refuse' => 0];
$count = ['answer' => 0, 'refuse' => 0];
$wrong = $times = [];
foreach ((require __DIR__ . '/questions.php')[$set] as $question => $sql) {
    $t = microtime(true);
    $r = $ai->ask($question, "accuracy-$set");
    $times[] = microtime(true) - $t;
    $kind = $sql === null ? 'refuse' : 'answer';
    $ok = $sql === null ? !$r['ok'] : $r['ok'] && $same($admin->query($sql)->fetchAll(PDO::FETCH_NUM), $r['rows']);
    $count[$kind]++;
    $right[$kind] += (int) $ok;
    fwrite(STDERR, ($ok ? "ok    " : "WRONG ") . round(end($times), 1) . "s  $question\n");
    if (!$ok) {
        $wrong[] = $question . "\n     " . ($r['ok'] ? $r['summary'] . ' [' . count($r['rows']) . ' rows]' : 'Refused: ' . $r['message']);
    }
}
sort($times);
echo "$set: {$right['answer']}/{$count['answer']} answered correctly, {$right['refuse']}/{$count['refuse']} refused correctly, median " . round($times[intdiv(count($times), 2)], 1) . "s\n";
echo $wrong ? "Wrong:\n  - " . implode("\n  - ", $wrong) . "\n" : '';
