<?php
/** Inspect one original role JSON supplied on stdin. Used by ../archived_display.py. */
namespace App\Http\Controllers { class Controller {} }

namespace {
use App\Http\Controllers\Api\AiController;
use App\Http\Controllers\Api\BaganrikiAnswer;
use App\Http\Controllers\Api\BaganrikiDecimal;
use App\Http\Controllers\Api\BaganrikiJson;
use App\Http\Controllers\Api\BaganrikiPrompt;

$paired = $argc === 5 && $argv[3] === '1st' && $argv[4] === '--with-peer';
if ($argc !== 4 && !$paired) {
    fwrite(STDERR, "Usage: php archived_display.php PHP_SOURCE_DIR RACE_ID ROLE [--with-peer] < input\n");
    exit(2);
}
[, $source, $raceId, $role] = $argv;
spl_autoload_register(static function (string $class) use ($source) {
    $path = $source . '/' . substr($class, strrpos($class, '\\') + 1) . '.php';
    if (is_file($path)) require_once $path;
});
if ($paired) {
    // Decimal first-body byte count, newline, and both original byte strings without re-encoding.
    $size = fgets(STDIN, 32);
    if (!is_string($size) || !preg_match('/^[1-9][0-9]*\n$/D', $size)) throw new RuntimeException('Invalid pair framing');
    $raw = stream_get_contents(STDIN, (int) $size);
    $peerRaw = stream_get_contents(STDIN);
    if (strlen($raw) !== (int) $size || $peerRaw === '') throw new RuntimeException('Incomplete pair');
} else {
    $raw = stream_get_contents(STDIN);
}
$decoded = BaganrikiJson::decode($raw);
if (!$decoded['ok']) throw new RuntimeException('Unparseable original: ' . $raceId);
$wire = $decoded['value'];
if ($wire['race_id'] !== $raceId || $wire['ai_role'] !== $role || !in_array($role, ['1st', '2nd'], true)) {
    throw new RuntimeException('Role or race differs from archive path: ' . $raceId);
}
$snapshot = (object) ['race_id' => $raceId, 'release_version' => $wire['prompt_version'],
    'snapshot_hash' => $wire['snapshot_hash'], 'input_json_' . $role => $raw];
$roleOnly = BaganrikiAnswer::displayInput($snapshot, $raceId);

// These old user payloads already store object members in sorted order. Retain every number
// token and container type, including empty arrays and objects, when projecting common JSON.
foreach (BaganrikiPrompt::HASH_EXCLUDE as $key) unset($wire[$key]);
$common = BaganrikiJson::encode($wire, $decoded['map']);
if (!hash_equals($snapshot->snapshot_hash, hash('sha256', $common))) {
    throw new RuntimeException('Original role projection differs from saved SHA-256: ' . $raceId);
}
$snapshot->common_json = $common;
$fromCommon = BaganrikiAnswer::displayInput($snapshot, $raceId);
$pairHash = null;
if ($paired) {
    // The archive has the two role payloads and their common digest, not a full snapshot SQL row.
    // Exercise only the retry's content/identity check; the database invalidation state is unknown.
    $pair = clone $snapshot;
    $pair->input_json_2nd = $peerRaw;
    $method = new ReflectionMethod(AiController::class, 'savedFreezeResult');
    if (PHP_VERSION_ID < 80100) { $method->setAccessible(true); }
    $verified = $method->invoke(null, $pair, $raceId);
    if (($verified['ok'] ?? null) !== true || ($verified['skipped'] ?? null) !== true
        || ($verified['snapshot_hash'] ?? null) !== $snapshot->snapshot_hash) {
        throw new RuntimeException('Saved-freeze pair did not match original seal: ' . $raceId);
    }
    $pairHash = $verified['snapshot_hash'];
}
foreach (['role' => $roleOnly, 'common' => $fromCommon] as $mode => $restored) {
    if (!$restored || !hash_equals($snapshot->snapshot_hash, hash('sha256', BaganrikiJson::encode($restored, $decoded['map'])))) {
        throw new RuntimeException("Restored $mode input changed JSON representation: $raceId");
    }
    // Re-encoding with the original type map can repair a numeric string. Check the value
    // actually returned to the renderer as well as the canonical byte hash.
    foreach ($decoded['map']['num'] as $encodedPath => $number) {
        $path = json_decode($encodedPath, true, 512, JSON_THROW_ON_ERROR);
        if (in_array($path[0], BaganrikiPrompt::HASH_EXCLUDE, true)) continue;
        $actual = $restored;
        $original = $wire;
        foreach ($path as $member) {
            $actual = $actual[$member];
            $original = $original[$member];
        }
        $matches = $number['exact'] ? $actual === $original
            : $actual instanceof BaganrikiDecimal && $actual->raw() === $number['raw'];
        if (!$matches) throw new RuntimeException("Restored $mode number type/value changed at $encodedPath: $raceId");
    }
}
$ranks = BaganrikiAnswer::displayRanks($fromCommon);
$rows = $past = [];
foreach ($ranks as $no => $rank) {
    $prices = BaganrikiAnswer::displayOdds($fromCommon, $no);
    $rows[(string) $no] = ['rank' => $rank, 'odds' => $prices];
    $past[(string) $no] = BaganrikiAnswer::predictionReason($fromCommon['source_registry'], $no, [], [], $fromCommon);
}
echo json_encode(['hash' => $snapshot->snapshot_hash, 'saved_pair_hash' => $pairHash, 'rows' => (object) $rows, 'past' => (object) $past],
    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
}
