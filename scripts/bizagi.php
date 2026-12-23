<?php
declare(strict_types=1);

const XPDL_NS = 'http://www.wfmc.org/2009/XPDL2.2';

exit(main($argv));

function main(array $argv): int
{
    $cmd = $argv[1] ?? '';
    $args = array_slice($argv, 2);
    if ($cmd === '' || in_array($cmd, ['help', '-h', '--help'], true)) {
        usage();
        return $cmd === '' ? 1 : 0;
    }
    try {
        return match ($cmd) {
            'list' => cmdList($args),
            'show' => cmdShow($args),
            'ascii' => cmdAscii($args),
            'validate' => cmdValidate($args),
            'add' => cmdAdd($args),
            'rename' => cmdRename($args),
            'delete' => cmdDelete($args),
            'connect' => cmdConnect($args),
            'disconnect' => cmdDisconnect($args),
            'message-connect' => cmdMessageConnect($args),
            'message-disconnect' => cmdMessageDisconnect($args),
            'message-rename' => cmdMessageRename($args),
            'rename-pool' => cmdRenamePool($args),
            'rename-lane' => cmdRenameLane($args),
            'move' => cmdMove($args),
            default => throw new RuntimeException("Perintah tidak dikenal: $cmd. Jalankan 'bizagi.php help'."),
        };
    } catch (Throwable $e) {
        fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
        return 1;
    }
}

function usage(): void
{
    echo <<<TXT
Bizagi Process Modeler CLI (.bpm = ZIP <-> .diag ZIP <-> XPDL 2.2 Diagram.xml)

Pemakaian:
  php bizagi.php list [--dir=knowledge/bizagi] [--json]
  php bizagi.php show <file> [--pool="..."] [--no-empty] [--json]
  php bizagi.php ascii <file> [--pool="..."] [--lane="..."] [--no-flows] [--no-empty]
  php bizagi.php validate <file> [--summary] [--json]
  php bizagi.php add <file> --type=task|start|end|gateway|subprocess --name="..." --pool="..." [--lane="..."] [--subprocess="..."] [--x= --y=] [--id=...] [--json]
  php bizagi.php rename <file> <node> [--name="..."] [--description="..."] [--documentation="..."] [--json]
  php bizagi.php delete <file> <node> [--json]
  php bizagi.php connect <file> --from=<node> --to=<node> [--label="..."] [--condition] [--expression="..."] [--id=...] [--json]
  php bizagi.php disconnect <file> --from=<node> --to=<node> [--json]
  php bizagi.php message-connect <file> --from=<node|pool> --to=<node|pool> [--label="..."] [--id=...] [--json]
  php bizagi.php message-disconnect <file> --from=<node|pool> --to=<node|pool> [--label="..."] [--json]
  php bizagi.php message-rename <file> <message-flow> --name="..." [--json]
  php bizagi.php rename-pool <file> <pool> --name="..." [--json]
  php bizagi.php rename-lane <file> <lane> [--pool="..."] --name="..." [--json]
  php bizagi.php move <file> <node> --x=<num> --y=<num> [--json]

<file> boleh path langsung, atau nama file di knowledge/bizagi.
<node> boleh GUID lengkap, 8 karakter awal GUID, atau nama node (harus unik).
Setiap perubahan menulis <file>.bak dan tervalidasi XML-nya sebelum disimpan.

TXT;
}

// ---------------------------------------------------------------------------
// Core model loading / saving
// ---------------------------------------------------------------------------

final class Bpm
{
    public function __construct(
        public string $path,
        public DOMDocument $doc,
        public DOMXPath $xp,
        public string $diagEntry,
        public string $diagramEntry
    ) {
    }
}

function findZipEntry(ZipArchive $z, string $suffix): ?string
{
    $needle = strtolower($suffix);
    for ($i = 0; $i < $z->numFiles; $i++) {
        $name = $z->getNameIndex($i);
        if ($name !== false && str_ends_with(strtolower($name), $needle)) {
            return $name;
        }
    }
    return null;
}

function loadBpm(string $path): Bpm
{
    if (!is_file($path)) {
        throw new RuntimeException("File tidak ditemukan: $path");
    }
    $outer = new ZipArchive();
    if ($outer->open($path) !== true) {
        throw new RuntimeException("Bukan file .bpm/ZIP yang valid: $path");
    }
    $diagEntry = null;
    for ($i = 0; $i < $outer->numFiles; $i++) {
        $name = $outer->getNameIndex($i);
        if ($name !== false && str_ends_with(strtolower($name), '.diag')) {
            $diagEntry = $name;
            break;
        }
    }
    if ($diagEntry === null) {
        $outer->close();
        throw new RuntimeException("Entry .diag tidak ditemukan di $path");
    }
    $diagBytes = $outer->getFromName($diagEntry);
    $outer->close();
    if ($diagBytes === false) {
        throw new RuntimeException("Gagal membaca entry .diag dari $path");
    }

    $tmp = tempnam(sys_get_temp_dir(), 'bizagi_');
    if ($tmp === false) {
        throw new RuntimeException('Gagal membuat file temp.');
    }
    file_put_contents($tmp, $diagBytes);
    $inner = new ZipArchive();
    if ($inner->open($tmp) !== true) {
        @unlink($tmp);
        throw new RuntimeException('Entry .diag bukan ZIP yang valid.');
    }
    $diagramEntry = findZipEntry($inner, 'Diagram.xml');
    $xml = $diagramEntry !== null ? $inner->getFromName($diagramEntry) : false;
    $inner->close();
    @unlink($tmp);
    if ($diagramEntry === null || $xml === false) {
        throw new RuntimeException('Diagram.xml tidak ditemukan di dalam .diag.');
    }

    $doc = new DOMDocument();
    $doc->preserveWhiteSpace = true;
    if (!$doc->loadXML($xml, LIBXML_NONET)) {
        throw new RuntimeException('Diagram.xml tidak bisa diparse.');
    }
    $xp = new DOMXPath($doc);
    $xp->registerNamespace('x', XPDL_NS);
    return new Bpm($path, $doc, $xp, $diagEntry, $diagramEntry);
}

function saveBpm(Bpm $b): void
{
    $xml = $b->doc->saveXML();
    if ($xml === false) {
        throw new RuntimeException('Gagal men-serialize XML.');
    }
    $check = new DOMDocument();
    if (!@$check->loadXML($xml, LIBXML_NONET)) {
        throw new RuntimeException('XML hasil edit tidak valid; file tidak ditulis.');
    }

    $backup = $b->path . '.bak';
    if (!copy($b->path, $backup)) {
        throw new RuntimeException("Gagal membuat backup: $backup");
    }

    $outer = new ZipArchive();
    if ($outer->open($b->path) !== true) {
        throw new RuntimeException('Gagal membuka .bpm untuk ditulis.');
    }
    $diagBytes = $outer->getFromName($b->diagEntry);
    $outer->close();
    if ($diagBytes === false) {
        throw new RuntimeException('Gagal membaca .diag untuk ditulis.');
    }

    $tmp = tempnam(sys_get_temp_dir(), 'bizagi_');
    if ($tmp === false) {
        throw new RuntimeException('Gagal membuat file temp.');
    }
    file_put_contents($tmp, $diagBytes);
    $inner = new ZipArchive();
    if ($inner->open($tmp) !== true) {
        @unlink($tmp);
        throw new RuntimeException('Gagal membuka .diag untuk ditulis.');
    }
    $inner->deleteName($b->diagramEntry);
    if (!$inner->addFromString($b->diagramEntry, $xml)) {
        $inner->close();
        @unlink($tmp);
        throw new RuntimeException('Gagal menulis Diagram.xml ke .diag.');
    }
    $inner->close();
    $newDiag = file_get_contents($tmp);
    @unlink($tmp);
    if ($newDiag === false) {
        throw new RuntimeException('Gagal membaca ulang .diag.');
    }

    $work = $b->path . '.tmp';
    if (!copy($b->path, $work)) {
        throw new RuntimeException('Gagal membuat file kerja sementara.');
    }
    $outer = new ZipArchive();
    if ($outer->open($work) !== true) {
        throw new RuntimeException('Gagal membuka file kerja.');
    }
    $outer->deleteName($b->diagEntry);
    if (!$outer->addFromString($b->diagEntry, $newDiag)) {
        $outer->close();
        @unlink($work);
        throw new RuntimeException('Gagal menulis .diag ke .bpm.');
    }
    $outer->close();
    if (!copy($work, $b->path)) {
        @unlink($work);
        throw new RuntimeException('Gagal menimpa file .bpm.');
    }
    @unlink($work);
}

// ---------------------------------------------------------------------------
// XML / model helpers
// ---------------------------------------------------------------------------

function childEl(DOMElement $el, string $local): ?DOMElement
{
    foreach ($el->childNodes as $c) {
        if ($c instanceof DOMElement && $c->localName === $local) {
            return $c;
        }
    }
    return null;
}

/** @return DOMElement[] */
function childEls(DOMElement $el, string $local): array
{
    $out = [];
    foreach ($el->childNodes as $c) {
        if ($c instanceof DOMElement && $c->localName === $local) {
            $out[] = $c;
        }
    }
    return $out;
}

function ensureChild(DOMElement $parent, string $local, array $before = []): DOMElement
{
    $existing = childEl($parent, $local);
    if ($existing) {
        return $existing;
    }
    $el = $parent->ownerDocument->createElementNS(XPDL_NS, $local);
    $insertBefore = null;
    foreach ($parent->childNodes as $c) {
        if ($c instanceof DOMElement && in_array($c->localName, $before, true)) {
            $insertBefore = $c;
            break;
        }
    }
    if ($insertBefore) {
        $parent->insertBefore($el, $insertBefore);
    } else {
        $parent->appendChild($el);
    }
    return $el;
}

/** @return array{x: float, y: float, width: float, height: float}|null */
function gfxOf(DOMElement $el): ?array
{
    $infos = childEl($el, 'NodeGraphicsInfos');
    if (!$infos) {
        return null;
    }
    $info = childEl($infos, 'NodeGraphicsInfo');
    if (!$info) {
        return null;
    }
    $coord = childEl($info, 'Coordinates');
    return [
        'x' => (float) ($coord?->getAttribute('XCoordinate') ?? 0),
        'y' => (float) ($coord?->getAttribute('YCoordinate') ?? 0),
        'width' => (float) $info->getAttribute('Width'),
        'height' => (float) $info->getAttribute('Height'),
    ];
}

function getPools(Bpm $b): array
{
    $pools = [];
    foreach ($b->xp->query('/x:Package/x:Pools/x:Pool') as $poolEl) {
        /** @var DOMElement $poolEl */
        $g = gfxOf($poolEl) ?? ['x' => 0.0, 'y' => 0.0, 'width' => 700.0, 'height' => 350.0];
        $lanes = [];
        $lanesEl = childEl($poolEl, 'Lanes');
        if ($lanesEl) {
            foreach (childEls($lanesEl, 'Lane') as $laneEl) {
                $lanes[] = [
                    'el' => $laneEl,
                    'id' => $laneEl->getAttribute('Id'),
                    'name' => $laneEl->getAttribute('Name'),
                    'gfx' => gfxOf($laneEl) ?? ['x' => 0.0, 'y' => 0.0, 'width' => 650.0, 'height' => 150.0],
                ];
            }
        }
        $pools[] = [
            'el' => $poolEl,
            'id' => $poolEl->getAttribute('Id'),
            'name' => $poolEl->getAttribute('Name'),
            'process' => $poolEl->getAttribute('Process'),
            'gfx' => $g,
            'lanes' => $lanes,
        ];
    }
    return $pools;
}

function getProcesses(Bpm $b): array
{
    $out = [];
    foreach ($b->xp->query('/x:Package/x:WorkflowProcesses/x:WorkflowProcess') as $p) {
        /** @var DOMElement $p */
        $out[] = [
            'el' => $p,
            'id' => $p->getAttribute('Id'),
            'name' => $p->getAttribute('Name'),
            'activitiesEl' => childEl($p, 'Activities'),
            'transitionsEl' => childEl($p, 'Transitions'),
            'activitySetsEl' => childEl($p, 'ActivitySets'),
        ];
    }
    return $out;
}

function laneRect(array $pool, array $lane): array
{
    return [
        'x' => $pool['gfx']['x'] + $lane['gfx']['x'],
        'y' => $pool['gfx']['y'] + $lane['gfx']['y'],
        'width' => $lane['gfx']['width'],
        'height' => $lane['gfx']['height'],
    ];
}

function laneOf(array $pool, array $gfx): ?array
{
    if (empty($pool['lanes'])) {
        return null;
    }
    $cx = $gfx['x'] + $gfx['width'] / 2;
    $cy = $gfx['y'] + $gfx['height'] / 2;
    foreach ($pool['lanes'] as $lane) {
        $r = laneRect($pool, $lane);
        if ($cx >= $r['x'] && $cx <= $r['x'] + $r['width'] && $cy >= $r['y'] && $cy <= $r['y'] + $r['height']) {
            return $lane;
        }
    }
    $best = null;
    $bestDist = PHP_FLOAT_MAX;
    foreach ($pool['lanes'] as $lane) {
        $r = laneRect($pool, $lane);
        $d = abs(($r['y'] + $r['height'] / 2) - $cy);
        if ($d < $bestDist) {
            $bestDist = $d;
            $best = $lane;
        }
    }
    return $best;
}

function activityType(DOMElement $a): string
{
    foreach ($a->childNodes as $c) {
        if (!($c instanceof DOMElement)) {
            continue;
        }
        switch ($c->localName) {
            case 'Event':
                foreach ($c->childNodes as $e) {
                    if ($e instanceof DOMElement) {
                        return match ($e->localName) {
                            'StartEvent' => 'start',
                            'EndEvent' => 'end',
                            'IntermediateEvent' => 'intermediate',
                            default => 'event',
                        };
                    }
                }
                return 'event';
            case 'Route':
                return 'gateway';
            case 'BlockActivity':
                return 'subprocess';
            case 'Implementation':
                return 'task';
        }
    }
    return 'unknown';
}

function allActivityRecords(Bpm $b): array
{
    $pools = getPools($b);
    $procs = getProcesses($b);
    $records = [];
    foreach ($procs as $proc) {
        $pool = null;
        foreach ($pools as $p) {
            if ($p['process'] === $proc['id']) {
                $pool = $p;
                break;
            }
        }
        $scopes = [[
            'el' => $proc['el'],
            'type' => 'process',
            'id' => $proc['id'],
            'name' => $proc['name'],
            'activitiesEl' => $proc['activitiesEl'],
            'transitionsEl' => $proc['transitionsEl'],
        ]];
        if ($proc['activitySetsEl']) {
            foreach (childEls($proc['activitySetsEl'], 'ActivitySet') as $as) {
                $scopes[] = [
                    'el' => $as,
                    'type' => 'activityset',
                    'id' => $as->getAttribute('Id'),
                    'name' => $as->getAttribute('Name'),
                    'activitiesEl' => childEl($as, 'Activities'),
                    'transitionsEl' => childEl($as, 'Transitions'),
                ];
            }
        }
        foreach ($scopes as $scope) {
            if (!$scope['activitiesEl']) {
                continue;
            }
            foreach (childEls($scope['activitiesEl'], 'Activity') as $act) {
                $g = gfxOf($act) ?? ['x' => 0.0, 'y' => 0.0, 'width' => 0.0, 'height' => 0.0];
                $lane = ($pool && $scope['type'] === 'process') ? laneOf($pool, $g) : null;
                $records[] = [
                    'el' => $act,
                    'id' => $act->getAttribute('Id'),
                    'name' => $act->getAttribute('Name'),
                    'type' => activityType($act),
                    'gfx' => $g,
                    'pool' => $pool,
                    'lane' => $lane,
                    'scope' => $scope,
                ];
            }
        }
    }
    return $records;
}

function fmtNum(float $n): string
{
    $s = rtrim(rtrim(sprintf('%.2F', $n), '0'), '.');
    return $s === '' || $s === '-0' ? '0' : $s;
}

function guidv4(): string
{
    $data = random_bytes(16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
    $hex = bin2hex($data);
    return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
}

// ---------------------------------------------------------------------------
// Summary + presentation
// ---------------------------------------------------------------------------

function buildSummary(Bpm $b): array
{
    $pools = getPools($b);
    $procs = getProcesses($b);
    $procById = [];
    foreach ($procs as $p) {
        $procById[$p['id']] = $p;
    }

    $summarizeScope = function (array $scope, ?array $pool, bool $useLanes): array {
        $acts = [];
        if ($scope['activitiesEl']) {
            foreach (childEls($scope['activitiesEl'], 'Activity') as $act) {
                $g = gfxOf($act) ?? ['x' => 0.0, 'y' => 0.0, 'width' => 0.0, 'height' => 0.0];
                $lane = ($pool && $useLanes) ? laneOf($pool, $g) : null;
                $docEl = childEl($act, 'Documentation');
                $acts[] = [
                    'id' => $act->getAttribute('Id'),
                    'name' => $act->getAttribute('Name'),
                    'type' => activityType($act),
                    'lane' => $lane['name'] ?? null,
                    'lane_id' => $lane['id'] ?? null,
                    'x' => $g['x'],
                    'y' => $g['y'],
                    'width' => $g['width'],
                    'height' => $g['height'],
                    'documentation' => trim((string) ($docEl?->textContent ?? '')),
                ];
            }
        }
        $flows = [];
        if ($scope['transitionsEl']) {
            foreach (childEls($scope['transitionsEl'], 'Transition') as $tr) {
                $cond = childEl($tr, 'Condition');
                $expr = null;
                if ($cond) {
                    $exprEl = childEl($cond, 'Expression');
                    $expr = trim((string) ($exprEl?->textContent ?? ''));
                    if ($expr === '') {
                        $expr = null;
                    }
                }
                $flows[] = [
                    'id' => $tr->getAttribute('Id'),
                    'from' => $tr->getAttribute('From'),
                    'to' => $tr->getAttribute('To'),
                    'name' => $tr->getAttribute('Name'),
                    'condition_type' => $cond?->getAttribute('Type') ?: null,
                    'expression' => $expr,
                ];
            }
        }
        return ['activities' => $acts, 'transitions' => $flows];
    };

    $packageEl = $b->xp->query('/x:Package')->item(0);
    $out = [
        'file' => $b->path,
        'package' => [
            'id' => $packageEl instanceof DOMElement ? $packageEl->getAttribute('Id') : '',
            'name' => $packageEl instanceof DOMElement ? $packageEl->getAttribute('Name') : '',
        ],
        'pools' => [],
        'message_flows' => [],
    ];

    foreach ($pools as $pool) {
        $pOut = [
            'id' => $pool['id'],
            'name' => $pool['name'],
            'process' => $pool['process'],
            'lanes' => array_map(function ($l) use ($pool) {
                $r = laneRect($pool, $l);
                return ['id' => $l['id'], 'name' => $l['name'], 'x' => $r['x'], 'y' => $r['y'], 'width' => $r['width'], 'height' => $r['height']];
            }, $pool['lanes']),
            'scopes' => [],
        ];
        $proc = $procById[$pool['process']] ?? null;
        if ($proc) {
            $main = $summarizeScope([
                'activitiesEl' => $proc['activitiesEl'],
                'transitionsEl' => $proc['transitionsEl'],
            ], $pool, true);
            $pOut['scopes'][] = [
                'kind' => 'process',
                'id' => $proc['id'],
                'name' => $proc['name'],
                'activities' => $main['activities'],
                'transitions' => $main['transitions'],
            ];
            if ($proc['activitySetsEl']) {
                foreach (childEls($proc['activitySetsEl'], 'ActivitySet') as $as) {
                    $s = $summarizeScope([
                        'activitiesEl' => childEl($as, 'Activities'),
                        'transitionsEl' => childEl($as, 'Transitions'),
                    ], $pool, false);
                    $pOut['scopes'][] = [
                        'kind' => 'activityset',
                        'id' => $as->getAttribute('Id'),
                        'name' => $as->getAttribute('Name'),
                        'activities' => $s['activities'],
                        'transitions' => $s['transitions'],
                    ];
                }
            }
        }
        $out['pools'][] = $pOut;
    }

    foreach ($b->xp->query('/x:Package/x:MessageFlows/x:MessageFlow') as $mf) {
        /** @var DOMElement $mf */
        $out['message_flows'][] = [
            'id' => $mf->getAttribute('Id'),
            'name' => $mf->getAttribute('Name'),
            'from' => $mf->getAttribute('Source'),
            'to' => $mf->getAttribute('Target'),
            'documentation' => trim((string) (childEl($mf, 'Documentation')?->textContent ?? '')),
        ];
    }
    return $out;
}

function labelMap(array $summary): array
{
    $map = [];
    foreach ($summary['pools'] as $pool) {
        $map[$pool['id']] = '{POOL ' . $pool['name'] . '}';
        foreach ($pool['scopes'] as $scope) {
            foreach ($scope['activities'] as $a) {
                $map[$a['id']] = nodeLabel($a);
            }
        }
    }
    return $map;
}

function messageFlowLine(array $mf, array $labels): string
{
    $from = $labels[$mf['from']] ?? ('{' . substr($mf['from'], 0, 8) . '}');
    $to = $labels[$mf['to']] ?? ('{' . substr($mf['to'], 0, 8) . '}');
    return $from . ' - - > ' . $to . ($mf['name'] !== '' ? " \"{$mf['name']}\"" : '');
}

function filterSummaryByPool(Bpm $b, array $summary, string $poolSel): array
{
    $pool = findPool($b, $poolSel);
    $poolId = $pool['id'];
    $ids = [$poolId => true];
    $kept = [];
    foreach ($summary['pools'] as $p) {
        if ($p['id'] !== $poolId) {
            continue;
        }
        foreach ($p['scopes'] as $scope) {
            foreach ($scope['activities'] as $a) {
                $ids[$a['id']] = true;
            }
        }
        $kept[] = $p;
    }
    $summary['pools'] = $kept;
    $summary['message_flows'] = array_values(array_filter($summary['message_flows'], fn($mf) => isset($ids[$mf['from']]) || isset($ids[$mf['to']])));
    return $summary;
}

function filterSummaryByLane(Bpm $b, array $summary, string $laneSel, ?string $poolSel = null): array
{
    $match = findLaneWithPool($b, $laneSel, $poolSel);
    $poolId = $match['pool']['id'];
    $laneId = $match['lane']['id'];
    $kept = [];
    $ids = [$poolId => true];
    foreach ($summary['pools'] as $p) {
        if ($p['id'] !== $poolId) {
            continue;
        }
        $scopes = [];
        foreach ($p['scopes'] as $scope) {
            if ($scope['kind'] !== 'process') {
                continue;
            }
            $acts = array_values(array_filter($scope['activities'], fn($a) => ($a['lane_id'] ?? null) === $laneId));
            if (!$acts) {
                continue;
            }
            $actIds = [];
            foreach ($acts as $a) {
                $actIds[$a['id']] = true;
                $ids[$a['id']] = true;
            }
            $flows = array_values(array_filter($scope['transitions'], fn($t) => isset($actIds[$t['from']]) || isset($actIds[$t['to']])));
            $scope['activities'] = $acts;
            $scope['transitions'] = $flows;
            $scopes[] = $scope;
        }
        $p['scopes'] = $scopes;
        $kept[] = $p;
    }
    $summary['pools'] = $kept;
    $summary['message_flows'] = array_values(array_filter($summary['message_flows'], fn($mf) => isset($ids[$mf['from']]) && isset($ids[$mf['to']])));
    return $summary;
}

function nodeLabel(array $a): string
{
    $short = substr($a['id'], 0, 8);
    $name = $a['name'];
    return match ($a['type']) {
        'start' => '(O) {' . $short . '}' . ($name !== '' ? ' ' . $name : ''),
        'end' => '((X)) ' . ($name !== '' ? $name . ' ' : '') . '{' . $short . '}',
        'gateway' => '<?> ' . ($name !== '' ? $name : '(tanpa nama)') . ' {' . $short . '}',
        'subprocess' => '[+ ' . ($name !== '' ? $name : '(tanpa nama)') . '] {' . $short . '}',
        'task' => '[' . ($name !== '' ? $name : '(tanpa nama)') . '] {' . $short . '}',
        default => '[' . ($name !== '' ? $name : $a['type']) . '] {' . $short . '}',
    };
}

function scopeAscii(array $scope, array $pool, string $indent = '  ', bool $showFlows = true, ?array $labelById = null): string
{
    if (!$scope['activities'] && (!$showFlows || !$scope['transitions'])) {
        return $indent . "(kosong)\n";
    }
    $out = '';
    if ($labelById === null) {
        $labelById = [];
        foreach ($scope['activities'] as $a) {
            $labelById[$a['id']] = nodeLabel($a);
        }
    }
    $groups = [];
    foreach ($scope['activities'] as $a) {
        $groups[$a['lane'] ?? '(tanpa lane)'][] = $a;
    }
    $useLanes = (($scope['kind'] ?? 'process') === 'process') && !empty($pool['lanes']);
    $laneOrder = $useLanes ? array_map(fn($l) => $l['name'], $pool['lanes']) : array_keys($groups);
    if ($useLanes && isset($groups['(tanpa lane)'])) {
        $laneOrder[] = '(tanpa lane)';
    }
    if (!$laneOrder) {
        $laneOrder = array_keys($groups);
    }
    foreach (array_unique($laneOrder) as $ln) {
        if (!isset($groups[$ln])) {
            continue;
        }
        if ($useLanes) {
            $out .= $indent . "LANE: $ln\n";
            foreach ($groups[$ln] as $a) {
                $out .= $indent . '  ' . nodeLabel($a) . "\n";
            }
        } else {
            foreach ($groups[$ln] as $a) {
                $out .= $indent . nodeLabel($a) . "\n";
            }
        }
    }
    if ($showFlows && $scope['transitions']) {
        $out .= $indent . "FLOWS\n";
        foreach ($scope['transitions'] as $t) {
            $from = $labelById[$t['from']] ?? ('{' . substr($t['from'], 0, 8) . '}');
            $to = $labelById[$t['to']] ?? ('{' . substr($t['to'], 0, 8) . '}');
            $arrow = $t['name'] !== '' ? " --{$t['name']}--> " : ' ──> ';
            $out .= $indent . "  $from$arrow$to\n";
        }
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Argument / lookup helpers
// ---------------------------------------------------------------------------

/** @return array{0: string[], 1: array<string, string|bool>} */
function parseArgs(array $args): array
{
    $pos = [];
    $opt = [];
    $count = count($args);
    for ($i = 0; $i < $count; $i++) {
        $a = $args[$i];
        if (str_starts_with($a, '--')) {
            $eq = strpos($a, '=');
            if ($eq !== false) {
                $opt[substr($a, 2, $eq - 2)] = substr($a, $eq + 1);
            } else {
                $key = substr($a, 2);
                $next = $args[$i + 1] ?? null;
                if ($next !== null && !str_starts_with($next, '--')) {
                    $opt[$key] = $next;
                    $i++;
                } else {
                    $opt[$key] = true;
                }
            }
        } else {
            $pos[] = $a;
        }
    }
    return [$pos, $opt];
}

function requireOpt(array $opt, string $key): string
{
    if (!isset($opt[$key]) || $opt[$key] === true || $opt[$key] === '') {
        throw new RuntimeException("Opsi --$key wajib diisi.");
    }
    return (string) $opt[$key];
}

function resolveFile(string $arg): string
{
    foreach ([$arg, 'knowledge/bizagi/' . $arg, 'knowledge/bizagi/' . $arg . '.bpm'] as $candidate) {
        if (is_file($candidate)) {
            return realpath($candidate) ?: $candidate;
        }
    }
    throw new RuntimeException("File .bpm tidak ditemukan: $arg");
}

function outJson(mixed $data): void
{
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
}

function findPool(Bpm $b, string $sel): array
{
    $pools = getPools($b);
    foreach ($pools as $p) {
        if ($p['id'] === $sel || $p['name'] === $sel) {
            return $p;
        }
    }
    foreach ($pools as $p) {
        if (strcasecmp($p['name'], $sel) === 0) {
            return $p;
        }
    }
    $matches = [];
    foreach ($pools as $p) {
        if (str_starts_with(strtolower($p['id']), strtolower($sel))) {
            $matches[] = $p;
        }
    }
    if (count($matches) === 1) {
        return $matches[0];
    }
    if (count($matches) > 1) {
        throw new RuntimeException("Selector pool \"$sel\" ambigu.");
    }
    $names = implode(', ', array_map(fn($p) => $p['name'], $pools));
    throw new RuntimeException("Pool tidak ditemukan: \"$sel\". Pool yang ada: $names");
}

function findLane(array $pool, string $sel): array
{
    foreach ($pool['lanes'] as $l) {
        if ($l['id'] === $sel || $l['name'] === $sel) {
            return $l;
        }
    }
    foreach ($pool['lanes'] as $l) {
        if (strcasecmp($l['name'], $sel) === 0) {
            return $l;
        }
    }
    $matches = [];
    foreach ($pool['lanes'] as $l) {
        if (str_starts_with(strtolower($l['id']), strtolower($sel))) {
            $matches[] = $l;
        }
    }
    if (count($matches) === 1) {
        return $matches[0];
    }
    $names = implode(', ', array_map(fn($l) => $l['name'], $pool['lanes']));
    throw new RuntimeException("Lane tidak ditemukan: \"$sel\" di pool \"{$pool['name']}\". Lane yang ada: $names");
}

function findProcessForPool(Bpm $b, array $pool): array
{
    foreach (getProcesses($b) as $p) {
        if ($p['id'] === $pool['process']) {
            return $p;
        }
    }
    throw new RuntimeException("WorkflowProcess untuk pool \"{$pool['name']}\" tidak ditemukan.");
}

function findActivity(Bpm $b, string $sel): array
{
    $records = allActivityRecords($b);
    foreach ($records as $r) {
        if (strcasecmp($r['id'], $sel) === 0) {
            return $r;
        }
    }
    $matches = [];
    foreach ($records as $r) {
        if (str_starts_with(strtolower($r['id']), strtolower($sel))) {
            $matches[] = $r;
        }
    }
    if (count($matches) === 1) {
        return $matches[0];
    }
    if (count($matches) > 1) {
        $list = implode(', ', array_map(fn($r) => substr($r['id'], 0, 8) . ' "' . $r['name'] . '"', $matches));
        throw new RuntimeException("Selector \"$sel\" ambigu, cocok dengan: $list");
    }
    foreach ($records as $r) {
        if ($r['name'] === $sel) {
            $matches[] = $r;
        }
    }
    if (!$matches) {
        foreach ($records as $r) {
            if (strcasecmp($r['name'], $sel) === 0) {
                $matches[] = $r;
            }
        }
    }
    if (count($matches) === 1) {
        return $matches[0];
    }
    if (count($matches) > 1) {
        $list = implode(', ', array_map(fn($r) => substr($r['id'], 0, 8) . ' "' . $r['name'] . '" (' . $r['type'] . ')', $matches));
        throw new RuntimeException("Selector \"$sel\" ambigu, cocok dengan: $list");
    }
    throw new RuntimeException("Node tidak ditemukan: \"$sel\"");
}

function findEndpoint(Bpm $b, string $sel): array
{
    $kind = null;
    if (stripos($sel, 'pool:') === 0) {
        $kind = 'pool';
        $sel = substr($sel, 5);
    } elseif (stripos($sel, 'node:') === 0 || stripos($sel, 'activity:') === 0) {
        $kind = 'activity';
        $sel = substr($sel, strpos($sel, ':') + 1);
    }
    $candidates = [];
    if ($kind !== 'activity') {
        foreach (getPools($b) as $p) {
            $candidates[] = ['kind' => 'pool', 'id' => $p['id'], 'name' => $p['name'], 'gfx' => $p['gfx'], 'el' => $p['el']];
        }
    }
    if ($kind !== 'pool') {
        foreach (allActivityRecords($b) as $r) {
            $candidates[] = ['kind' => 'activity', 'id' => $r['id'], 'name' => $r['name'], 'gfx' => $r['gfx'], 'el' => $r['el']];
        }
    }
    foreach ($candidates as $c) {
        if (strcasecmp($c['id'], $sel) === 0) {
            return $c;
        }
    }
    $matches = [];
    foreach ($candidates as $c) {
        if (str_starts_with(strtolower($c['id']), strtolower($sel))) {
            $matches[] = $c;
        }
    }
    if (count($matches) === 1) {
        return $matches[0];
    }
    if (count($matches) > 1) {
        $list = implode(', ', array_map(fn($c) => $c['kind'] . ':' . substr($c['id'], 0, 8) . ' "' . $c['name'] . '"', $matches));
        throw new RuntimeException("Endpoint \"$sel\" ambigu, cocok dengan: $list");
    }
    foreach ([false, true] as $ci) {
        $matches = [];
        foreach ($candidates as $c) {
            $match = $ci ? strcasecmp($c['name'], $sel) === 0 : $c['name'] === $sel;
            if ($match) {
                $matches[] = $c;
            }
        }
        if (count($matches) === 1) {
            return $matches[0];
        }
        if (count($matches) > 1) {
            $list = implode(', ', array_map(fn($c) => $c['kind'] . ':' . substr($c['id'], 0, 8) . ' "' . $c['name'] . '"', $matches));
            throw new RuntimeException("Endpoint \"$sel\" ambigu, cocok dengan: $list (gunakan prefix pool: atau node:)");
        }
    }
    throw new RuntimeException("Endpoint tidak ditemukan: \"$sel\" (bisa node atau pool; gunakan prefix pool: atau node: bila perlu)");
}

function findMessageFlow(Bpm $b, string $sel): DOMElement
{
    $flows = [];
    foreach ($b->xp->query('/x:Package/x:MessageFlows/x:MessageFlow') as $mf) {
        if ($mf instanceof DOMElement) {
            $flows[] = $mf;
        }
    }
    foreach ($flows as $mf) {
        if (strcasecmp($mf->getAttribute('Id'), $sel) === 0) {
            return $mf;
        }
    }
    $matches = [];
    foreach ($flows as $mf) {
        if (str_starts_with(strtolower($mf->getAttribute('Id')), strtolower($sel))) {
            $matches[] = $mf;
        }
    }
    if (count($matches) === 1) {
        return $matches[0];
    }
    if (count($matches) > 1) {
        $list = implode(', ', array_map(fn($mf) => substr($mf->getAttribute('Id'), 0, 8) . ' "' . $mf->getAttribute('Name') . '"', $matches));
        throw new RuntimeException("Selector message flow \"$sel\" ambigu, cocok dengan: $list");
    }
    foreach ([false, true] as $ci) {
        $matches = [];
        foreach ($flows as $mf) {
            $name = $mf->getAttribute('Name');
            $match = $ci ? strcasecmp($name, $sel) === 0 : $name === $sel;
            if ($match) {
                $matches[] = $mf;
            }
        }
        if (count($matches) === 1) {
            return $matches[0];
        }
        if (count($matches) > 1) {
            $list = implode(', ', array_map(fn($mf) => substr($mf->getAttribute('Id'), 0, 8) . ' "' . $mf->getAttribute('Name') . '"', $matches));
            throw new RuntimeException("Selector message flow \"$sel\" ambigu, cocok dengan: $list");
        }
    }
    throw new RuntimeException("Message flow tidak ditemukan: \"$sel\"");
}

function findLaneWithPool(Bpm $b, string $sel, ?string $poolSel = null): array
{
    $pools = $poolSel !== null ? [findPool($b, $poolSel)] : getPools($b);
    $candidates = [];
    foreach ($pools as $pool) {
        foreach ($pool['lanes'] as $lane) {
            $candidates[] = ['pool' => $pool, 'lane' => $lane];
        }
    }
    foreach ($candidates as $c) {
        if (strcasecmp($c['lane']['id'], $sel) === 0) {
            return $c;
        }
    }
    $matches = [];
    foreach ($candidates as $c) {
        if (str_starts_with(strtolower($c['lane']['id']), strtolower($sel))) {
            $matches[] = $c;
        }
    }
    if (count($matches) === 1) {
        return $matches[0];
    }
    if (count($matches) > 1) {
        $list = implode(', ', array_map(fn($c) => substr($c['lane']['id'], 0, 8) . ' "' . $c['lane']['name'] . '" (pool ' . $c['pool']['name'] . ')', $matches));
        throw new RuntimeException("Selector lane \"$sel\" ambigu, cocok dengan: $list");
    }
    foreach ([false, true] as $ci) {
        $matches = [];
        foreach ($candidates as $c) {
            $match = $ci ? strcasecmp($c['lane']['name'], $sel) === 0 : $c['lane']['name'] === $sel;
            if ($match) {
                $matches[] = $c;
            }
        }
        if (count($matches) === 1) {
            return $matches[0];
        }
        if (count($matches) > 1) {
            $list = implode(', ', array_map(fn($c) => $c['lane']['name'] . ' (pool ' . $c['pool']['name'] . ')', $matches));
            throw new RuntimeException("Lane \"$sel\" ambigu, ada di beberapa pool: $list. Gunakan --pool=\"...\".");
        }
    }
    throw new RuntimeException("Lane tidak ditemukan: \"$sel\"");
}

function owningProcessElement(Bpm $b, DOMElement $scopeEl): DOMElement
{
    foreach (getProcesses($b) as $proc) {
        if ($proc['el']->isSameNode($scopeEl)) {
            return $proc['el'];
        }
        if ($proc['activitySetsEl']) {
            foreach (childEls($proc['activitySetsEl'], 'ActivitySet') as $as) {
                if ($as->isSameNode($scopeEl)) {
                    return $proc['el'];
                }
            }
        }
    }
    throw new RuntimeException('WorkflowProcess pemilik scope tidak ditemukan.');
}

function activitySetBySubprocess(Bpm $b, array $rec): array
{
    if ($rec['type'] !== 'subprocess') {
        throw new RuntimeException("Node \"{$rec['name']}\" bukan sub-process.");
    }
    $ba = childEl($rec['el'], 'BlockActivity');
    $setId = $ba?->getAttribute('ActivitySetId');
    if ($setId === null || $setId === '') {
        throw new RuntimeException("Sub-process \"{$rec['name']}\" tidak punya ActivitySetId.");
    }
    foreach ($b->xp->query('//x:ActivitySet') as $as) {
        if ($as instanceof DOMElement && $as->getAttribute('Id') === $setId) {
            return [
                'el' => $as,
                'id' => $setId,
                'name' => $as->getAttribute('Name'),
                'activitiesEl' => childEl($as, 'Activities'),
                'transitionsEl' => childEl($as, 'Transitions'),
            ];
        }
    }
    throw new RuntimeException("ActivitySet $setId untuk sub-process \"{$rec['name']}\" tidak ditemukan.");
}

function placeInRect(array $rect, float $w, float $h, array $existing, string $label): array
{
    $pad = 10.0;
    if (!$existing) {
        return [$rect['x'] + 50, $rect['y'] + ($rect['height'] - $h) / 2, null];
    }
    $maxRight = null;
    $maxBottom = null;
    foreach ($existing as $g) {
        $right = $g['x'] + $g['width'];
        $bottom = $g['y'] + $g['height'];
        if ($maxRight === null || $right > $maxRight) {
            $maxRight = $right;
        }
        if ($maxBottom === null || $bottom > $maxBottom) {
            $maxBottom = $bottom;
        }
    }
    $centerY = $rect['y'] + ($rect['height'] - $h) / 2;
    $x = $maxRight + 110;
    if ($x + $w <= $rect['x'] + $rect['width'] - $pad) {
        return [$x, $centerY, null];
    }
    $nextX = $rect['x'] + 50;
    $nextY = $maxBottom + 40;
    if ($nextY + $h <= $rect['y'] + $rect['height'] - 5) {
        return [$nextX, $nextY, null];
    }
    return [$x, $centerY, "$label tidak cukup ruang; node diletakkan di luar batas (x=" . fmtNum($x) . ') — gunakan move untuk merapikan.'];
}

function placeInActivitySet(array $existing, float $w, float $h): array
{
    if (!$existing) {
        return [80.0, 80.0, null];
    }
    $maxRight = null;
    $minY = null;
    foreach ($existing as $g) {
        $right = $g['x'] + $g['width'];
        if ($maxRight === null || $right > $maxRight) {
            $maxRight = $right;
        }
        if ($minY === null || $g['y'] < $minY) {
            $minY = $g['y'];
        }
    }
    return [$maxRight + 110, (float) $minY, null];
}

// ---------------------------------------------------------------------------
// Commands: read
// ---------------------------------------------------------------------------

function cmdList(array $args): int
{
    [$pos, $opt] = parseArgs($args);
    $dir = (string) ($opt['dir'] ?? 'knowledge/bizagi');
    if (!is_dir($dir)) {
        throw new RuntimeException("Direktori tidak ditemukan: $dir");
    }
    $files = [];
    foreach (scandir($dir) ?: [] as $f) {
        if (str_ends_with(strtolower($f), '.bpm')) {
            $files[] = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $f;
        }
    }
    sort($files);
    $rows = [];
    foreach ($files as $file) {
        try {
            $b = loadBpm($file);
            $records = allActivityRecords($b);
            $flows = 0;
            foreach ($b->xp->query('//x:Transitions/x:Transition') as $_) {
                $flows++;
            }
            $pools = getPools($b);
            $rows[] = [
                'file' => $file,
                'name' => basename($file),
                'size' => filesize($file),
                'pools' => count($pools),
                'lanes' => array_sum(array_map(fn($p) => count($p['lanes']), $pools)),
                'nodes' => count($records),
                'flows' => $flows,
                'modified' => date('Y-m-d H:i', filemtime($file)),
            ];
        } catch (Throwable $e) {
            $rows[] = ['file' => $file, 'name' => basename($file), 'error' => $e->getMessage()];
        }
    }
    if (isset($opt['json'])) {
        outJson($rows);
        return 0;
    }
    if (!$rows) {
        echo "Tidak ada file .bpm di $dir\n";
        return 0;
    }
    foreach ($rows as $r) {
        if (isset($r['error'])) {
            echo "{$r['name']} | ERROR: {$r['error']}\n";
            continue;
        }
        echo "{$r['name']} | pools={$r['pools']} lanes={$r['lanes']} nodes={$r['nodes']} flows={$r['flows']} | modified={$r['modified']}\n";
    }
    return 0;
}

function cmdShow(array $args): int
{
    [$pos, $opt] = parseArgs($args);
    if (!isset($pos[0])) {
        throw new RuntimeException('Pemakaian: show <file> [--pool="..."] [--no-empty] [--json]');
    }
    $b = loadBpm(resolveFile($pos[0]));
    $s = buildSummary($b);
    $full = $s;
    if (isset($opt['pool']) && $opt['pool'] !== true && $opt['pool'] !== '') {
        $s = filterSummaryByPool($b, $s, (string) $opt['pool']);
    }
    if (isset($opt['json'])) {
        outJson($s);
        return 0;
    }
    $noEmpty = isset($opt['no-empty']);
    echo "File: {$s['file']}\n";
    echo "Package: {$s['package']['name']} ({$s['package']['id']})\n";
    foreach ($s['pools'] as $pool) {
        if ($noEmpty) {
            $hasAny = false;
            foreach ($pool['scopes'] as $scope) {
                if ($scope['activities'] || $scope['transitions']) {
                    $hasAny = true;
                    break;
                }
            }
            if (!$hasAny) {
                continue;
            }
        }
        echo "\nPOOL: {$pool['name']} {" . substr($pool['id'], 0, 8) . "}\n";
        if ($pool['lanes']) {
            echo "  LANES:\n";
            foreach ($pool['lanes'] as $l) {
                echo "    - {$l['name']} {" . substr($l['id'], 0, 8) . "} x=" . fmtNum($l['x']) . ' y=' . fmtNum($l['y']) . ' w=' . fmtNum($l['width']) . ' h=' . fmtNum($l['height']) . "\n";
            }
        }
        foreach ($pool['scopes'] as $scope) {
            if ($noEmpty && $scope['kind'] === 'activityset' && !$scope['activities'] && !$scope['transitions']) {
                continue;
            }
            $tag = $scope['kind'] === 'process' ? 'PROCESS' : 'SUB-PROCESS';
            echo "  $tag: {$scope['name']} {" . substr($scope['id'], 0, 8) . "}\n";
            if (!$scope['activities'] && !$scope['transitions']) {
                echo "    (kosong)\n";
                continue;
            }
            foreach ($scope['activities'] as $a) {
                $lane = $a['lane'] ?? '-';
                echo '    ' . str_pad($a['type'], 9) . ' "' . $a['name'] . '" lane=' . $lane
                    . ' x=' . fmtNum($a['x']) . ' y=' . fmtNum($a['y'])
                    . ' w=' . fmtNum($a['width']) . ' h=' . fmtNum($a['height'])
                    . ' {' . substr($a['id'], 0, 8) . "}\n";
            }
            foreach ($scope['transitions'] as $t) {
                $label = $t['name'] !== '' ? ' "' . $t['name'] . '"' : '';
                echo '    flow {' . substr($t['from'], 0, 8) . '} -> {' . substr($t['to'], 0, 8) . "}$label {" . substr($t['id'], 0, 8) . "}\n";
            }
        }
    }
    if ($s['message_flows']) {
        echo "\nMESSAGE FLOWS:\n";
        $labels = labelMap($full);
        foreach ($s['message_flows'] as $mf) {
            echo '  ' . messageFlowLine($mf, $labels) . ' {' . substr($mf['id'], 0, 8) . "}\n";
        }
    }
    return 0;
}

function cmdAscii(array $args): int
{
    [$pos, $opt] = parseArgs($args);
    if (!isset($pos[0])) {
        throw new RuntimeException('Pemakaian: ascii <file> [--pool="..."] [--lane="..."] [--no-flows] [--no-empty]');
    }
    $b = loadBpm(resolveFile($pos[0]));
    $full = buildSummary($b);
    $labels = labelMap($full);
    $s = $full;
    $poolSel = isset($opt['pool']) && $opt['pool'] !== true && $opt['pool'] !== '' ? (string) $opt['pool'] : null;
    $laneSel = isset($opt['lane']) && $opt['lane'] !== true && $opt['lane'] !== '' ? (string) $opt['lane'] : null;
    if ($laneSel !== null) {
        $s = filterSummaryByLane($b, $s, $laneSel, $poolSel);
    } elseif ($poolSel !== null) {
        $s = filterSummaryByPool($b, $s, $poolSel);
    }
    $showFlows = !isset($opt['no-flows']);
    $noEmpty = isset($opt['no-empty']);
    $out = "LEGEND: (O) Start Event  ((X)) End Event  [ Task ]  [+ Sub-Process ]  <?> Exclusive Gateway  ──> Sequence Flow  --label-->  - - > Message Flow\n";
    foreach ($s['pools'] as $pool) {
        if ($noEmpty) {
            $hasAny = false;
            foreach ($pool['scopes'] as $scope) {
                if ($scope['activities'] || ($showFlows && $scope['transitions'])) {
                    $hasAny = true;
                    break;
                }
            }
            if (!$hasAny) {
                continue;
            }
        }
        $out .= "\nPOOL: {$pool['name']}\n";
        if ($pool['lanes']) {
            $out .= '  lanes: ' . implode(', ', array_map(fn($l) => $l['name'], $pool['lanes'])) . "\n";
        }
        foreach ($pool['scopes'] as $scope) {
            if ($noEmpty && $scope['kind'] === 'activityset' && !$scope['activities'] && !$scope['transitions']) {
                continue;
            }
            if ($scope['kind'] === 'process') {
                $out .= scopeAscii($scope, $pool, '  ', $showFlows, $labels);
            } else {
                $out .= "\n## Sub-Process: {$scope['name']} {" . substr($scope['id'], 0, 8) . "} (POOL: {$pool['name']})\n";
                $out .= scopeAscii($scope, $pool, '  ', $showFlows, $labels);
            }
        }
    }
    if ($s['message_flows']) {
        $out .= "\nMESSAGE FLOWS\n";
        foreach ($s['message_flows'] as $mf) {
            $out .= '  ' . messageFlowLine($mf, $labels) . "\n";
        }
    }
    echo $out;
    return 0;
}

// ---------------------------------------------------------------------------
// Validate
// ---------------------------------------------------------------------------

function validateModel(Bpm $b): array
{
    $issues = [];
    $add = function (string $sev, string $code, string $message, ?string $ref = null) use (&$issues): void {
        $issues[] = ['severity' => $sev, 'code' => $code, 'message' => $message, 'ref' => $ref];
    };

    $pools = getPools($b);
    $procs = getProcesses($b);
    $procById = [];
    foreach ($procs as $p) {
        $procById[$p['id']] = $p;
    }

    $poolByProc = [];
    foreach ($pools as $pool) {
        $poolByProc[$pool['process']] = $pool;
        if (!isset($procById[$pool['process']])) {
            $add('error', 'POOL_PROCESS_MISSING', "Pool \"{$pool['name']}\" merujuk WorkflowProcess {$pool['process']} yang tidak ada.", $pool['id']);
        }
    }
    foreach ($procs as $proc) {
        if (!isset($poolByProc[$proc['id']])) {
            $add('warn', 'ORPHAN_PROCESS', "WorkflowProcess \"{$proc['name']}\" tidak direferensikan pool mana pun.", $proc['id']);
        }
    }

    foreach ($pools as $pool) {
        $proc = $procById[$pool['process']] ?? null;
        if (!$proc) {
            continue;
        }
        $sets = [];
        if ($proc['activitySetsEl']) {
            foreach (childEls($proc['activitySetsEl'], 'ActivitySet') as $as) {
                $sets[$as->getAttribute('Id')] = $as;
            }
        }
        $referencedSets = [];
        if ($proc['activitiesEl']) {
            foreach (childEls($proc['activitiesEl'], 'Activity') as $a) {
                if (activityType($a) === 'subprocess') {
                    $ba = childEl($a, 'BlockActivity');
                    $asid = $ba?->getAttribute('ActivitySetId');
                    if ($asid !== null && $asid !== '') {
                        $referencedSets[$asid] = true;
                        if (!isset($sets[$asid])) {
                            $add('error', 'SUBPROCESS_SET_MISSING', "Sub-process \"{$a->getAttribute('Name')}\" merujuk ActivitySet $asid yang tidak ada.", $a->getAttribute('Id'));
                        }
                    }
                }
            }
        }
        foreach ($sets as $asid => $as) {
            if (!isset($referencedSets[$asid])) {
                $add('warn', 'UNUSED_ACTIVITY_SET', "ActivitySet \"{$as->getAttribute('Name')}\" tidak dipakai sub-process mana pun.", $asid);
            }
        }

        validateScope($b, $pool, $proc['activitiesEl'], $proc['transitionsEl'], $proc['name'], $add, true);
        foreach ($sets as $asid => $as) {
            validateScope($b, $pool, childEl($as, 'Activities'), childEl($as, 'Transitions'), $as->getAttribute('Name'), $add, false);
        }
    }

    $allRecords = allActivityRecords($b);
    $validEndpoints = [];
    foreach ($allRecords as $r) {
        $validEndpoints[$r['id']] = true;
    }
    foreach ($pools as $pool) {
        $validEndpoints[$pool['id']] = true;
    }
    foreach ($b->xp->query('/x:Package/x:MessageFlows/x:MessageFlow') as $mf) {
        /** @var DOMElement $mf */
        $src = $mf->getAttribute('Source');
        $dst = $mf->getAttribute('Target');
        $id = $mf->getAttribute('Id');
        if (!isset($validEndpoints[$src])) {
            $add('error', 'MESSAGE_FLOW_SOURCE_MISSING', "MessageFlow Source=$src tidak ada.", $id);
        }
        if (!isset($validEndpoints[$dst])) {
            $add('error', 'MESSAGE_FLOW_TARGET_MISSING', "MessageFlow Target=$dst tidak ada.", $id);
        }
    }

    $counts = ['error' => 0, 'warn' => 0, 'info' => 0];
    foreach ($issues as $i) {
        $counts[$i['severity']]++;
    }
    return [
        'file' => $b->path,
        'errors' => $counts['error'],
        'warnings' => $counts['warn'],
        'infos' => $counts['info'],
        'issues' => $issues,
    ];
}

function validateScope(Bpm $b, array $pool, ?DOMElement $actsEl, ?DOMElement $transEl, string $scopeName, callable $add, bool $isProcess): void
{
    $nodes = [];
    if ($actsEl) {
        foreach (childEls($actsEl, 'Activity') as $a) {
            $id = $a->getAttribute('Id');
            $type = activityType($a);
            $name = $a->getAttribute('Name');
            if (isset($nodes[$id])) {
                $add('error', 'DUPLICATE_NODE_ID', "Id node ganda: $id", $id);
            }
            $nodes[$id] = ['type' => $type, 'name' => $name];
            if (in_array($type, ['task', 'gateway', 'subprocess'], true) && trim($name) === '') {
                $add('error', 'UNNAMED_NODE', "Node $type {$id} tidak punya nama.", $id);
            }
            if ($type === 'unknown') {
                $add('warn', 'UNKNOWN_NODE_TYPE', "Node {$id} bertipe tidak dikenal.", $id);
            }
            if ($isProcess && !empty($pool['lanes'])) {
                $g = gfxOf($a);
                if ($g) {
                    $inside = false;
                    $cx = $g['x'] + $g['width'] / 2;
                    $cy = $g['y'] + $g['height'] / 2;
                    foreach ($pool['lanes'] as $lane) {
                        $r = laneRect($pool, $lane);
                        if ($cx >= $r['x'] && $cx <= $r['x'] + $r['width'] && $cy >= $r['y'] && $cy <= $r['y'] + $r['height']) {
                            $inside = true;
                            break;
                        }
                    }
                    if (!$inside) {
                        $add('warn', 'NODE_OUTSIDE_LANES', "Node \"$name\" ({$id}) berada di luar area lane mana pun.", $id);
                    }
                }
            }
        }
    }

    $outEdges = [];
    $inEdges = [];
    $pairs = [];
    if ($transEl) {
        foreach (childEls($transEl, 'Transition') as $tr) {
            $tid = $tr->getAttribute('Id');
            $from = $tr->getAttribute('From');
            $to = $tr->getAttribute('To');
            if (!isset($nodes[$from])) {
                $add('error', 'TRANSITION_FROM_MISSING', "Transisi {$tid} berangkat dari node $from yang tidak ada di scope \"$scopeName\".", $tid);
            }
            if (!isset($nodes[$to])) {
                $add('error', 'TRANSITION_TO_MISSING', "Transisi {$tid} menuju node $to yang tidak ada di scope \"$scopeName\".", $tid);
            }
            if ($from === $to) {
                $add('warn', 'SELF_LOOP', "Transisi {$tid} adalah self-loop pada node $from.", $tid);
            }
            $pair = "$from->$to";
            if (isset($pairs[$pair])) {
                $add('warn', 'DUPLICATE_FLOW', "Ada lebih dari satu transisi dari $from ke $to.", $tid);
            }
            $pairs[$pair] = true;
            $outEdges[$from][] = $tr;
            $inEdges[$to][] = $tr;
        }
    }

    if (!$nodes) {
        if ($isProcess) {
            $add('info', 'EMPTY_PROCESS', "Proses \"$scopeName\" tidak punya activity.", null);
        }
        return;
    }

    $starts = [];
    $ends = [];
    foreach ($nodes as $id => $n) {
        if ($n['type'] === 'start') {
            $starts[] = $id;
        }
        if ($n['type'] === 'end') {
            $ends[] = $id;
        }
        if ($n['type'] !== 'start' && empty($inEdges[$id])) {
            $add('warn', 'NO_INCOMING', "Node \"{$n['name']}\" ({$id}) tidak punya alur masuk.", $id);
        }
        if ($n['type'] !== 'end' && empty($outEdges[$id])) {
            $add('warn', 'NO_OUTGOING', "Node \"{$n['name']}\" ({$id}) tidak punya alur keluar.", $id);
        }
        if ($n['type'] === 'gateway') {
            $outs = $outEdges[$id] ?? [];
            if (count($outs) < 2) {
                $add('warn', 'GATEWAY_BRANCH', "Gateway \"{$n['name']}\" ({$id}) punya kurang dari 2 alur keluar.", $id);
            }
            $labels = [];
            foreach ($outs as $tr) {
                $label = trim($tr->getAttribute('Name'));
                if ($label === '') {
                    $cond = childEl($tr, 'Condition');
                    $expr = $cond ? childEl($cond, 'Expression') : null;
                    $label = trim((string) ($expr?->textContent ?? ''));
                }
                if ($label === '') {
                    $add('warn', 'GATEWAY_UNLABELED_FLOW', "Cabang gateway \"{$n['name']}\" ({$id}) belum berlabel.", $tr->getAttribute('Id'));
                } elseif (isset($labels[$label])) {
                    $add('warn', 'GATEWAY_DUPLICATE_LABEL', "Gateway \"{$n['name']}\" ({$id}) punya label cabang ganda: \"$label\".", $id);
                }
                $labels[$label] = true;
            }
        }
    }
    if (!$starts) {
        $add('error', 'NO_START', "Scope \"$scopeName\" tidak punya start event.", null);
    }
    if (count($starts) > 1) {
        $add('warn', 'MULTIPLE_START', "Scope \"$scopeName\" punya " . count($starts) . ' start event.', null);
    }
    if (!$ends) {
        $add('error', 'NO_END', "Scope \"$scopeName\" tidak punya end event.", null);
    }

    if ($starts) {
        $reachable = [];
        $queue = $starts;
        while ($queue) {
            $id = array_shift($queue);
            if (isset($reachable[$id])) {
                continue;
            }
            $reachable[$id] = true;
            foreach ($outEdges[$id] ?? [] as $tr) {
                $to = $tr->getAttribute('To');
                if (isset($nodes[$to]) && !isset($reachable[$to])) {
                    $queue[] = $to;
                }
            }
        }
        foreach ($nodes as $id => $n) {
            if (!isset($reachable[$id])) {
                $add('warn', 'UNREACHABLE', "Node \"{$n['name']}\" ({$id}) tidak dapat dicapai dari start event.", $id);
            }
        }
    }
    if ($ends) {
        $canEnd = [];
        $queue = $ends;
        while ($queue) {
            $id = array_shift($queue);
            if (isset($canEnd[$id])) {
                continue;
            }
            $canEnd[$id] = true;
            foreach ($inEdges[$id] ?? [] as $tr) {
                $from = $tr->getAttribute('From');
                if (isset($nodes[$from]) && !isset($canEnd[$from])) {
                    $queue[] = $from;
                }
            }
        }
        foreach ($nodes as $id => $n) {
            if (!isset($canEnd[$id])) {
                $add('warn', 'NO_PATH_TO_END', "Node \"{$n['name']}\" ({$id}) tidak punya jalur menuju end event.", $id);
            }
        }
    }
}

function cmdValidate(array $args): int
{
    [$pos, $opt] = parseArgs($args);
    if (!isset($pos[0])) {
        throw new RuntimeException('Pemakaian: validate <file> [--summary] [--json]');
    }
    $b = loadBpm(resolveFile($pos[0]));
    $res = validateModel($b);
    if (isset($opt['json'])) {
        outJson($res);
    } elseif (isset($opt['summary'])) {
        echo "{$res['errors']} error(s), {$res['warnings']} warning(s), {$res['infos']} info.\n";
    } else {
        echo "Validate: {$res['file']}\n";
        foreach ($res['issues'] as $i) {
            $tag = strtoupper($i['severity']);
            echo "[$tag] {$i['code']}: {$i['message']}" . ($i['ref'] ? ' (ref ' . substr($i['ref'], 0, 8) . ')' : '') . "\n";
        }
        echo "\n{$res['errors']} error(s), {$res['warnings']} warning(s), {$res['infos']} info.\n";
    }
    return $res['errors'] > 0 ? 1 : 0;
}

// ---------------------------------------------------------------------------
// Commands: mutations
// ---------------------------------------------------------------------------

function buildFormatting(Bpm $b): DOMElement
{
    $doc = $b->doc;
    $fmt = $doc->createElementNS(XPDL_NS, 'Formatting');
    $map = [
        'Alignment' => 'Center',
        'FontName' => 'Segoe UI',
        'SizeFont' => '8',
        'Bold' => 'false',
        'Italic' => 'false',
        'Strikeout' => 'false',
        'Underline' => 'false',
        'ColorFont' => '-16777216',
    ];
    foreach ($map as $tag => $val) {
        $el = $doc->createElementNS(XPDL_NS, $tag);
        $el->textContent = $val;
        $fmt->appendChild($el);
    }
    return $fmt;
}

function buildFallbackActivity(Bpm $b, string $type, float $x, float $y, float $w, float $h): DOMElement
{
    $doc = $b->doc;
    $a = $doc->createElementNS(XPDL_NS, 'Activity');
    $a->appendChild($doc->createElementNS(XPDL_NS, 'Description'));

    $colors = match ($type) {
        'start' => ['-10311914', '-1638505'],
        'end' => ['-6750208', '-1135958'],
        'gateway' => ['-5855715', '-52'],
        default => ['-16553830', '-1249281'],
    };

    switch ($type) {
        case 'start':
            $ev = $doc->createElementNS(XPDL_NS, 'Event');
            $se = $doc->createElementNS(XPDL_NS, 'StartEvent');
            $se->setAttribute('Trigger', 'None');
            $ev->appendChild($se);
            $a->appendChild($ev);
            break;
        case 'end':
            $ev = $doc->createElementNS(XPDL_NS, 'Event');
            $ee = $doc->createElementNS(XPDL_NS, 'EndEvent');
            $ee->setAttribute('Result', 'None');
            $ev->appendChild($ee);
            $a->appendChild($ev);
            break;
        case 'gateway':
            $a->appendChild($doc->createElementNS(XPDL_NS, 'Route'));
            break;
        case 'subprocess':
            $a->appendChild($doc->createElementNS(XPDL_NS, 'BlockActivity'));
            $a->appendChild($doc->createElementNS(XPDL_NS, 'Performers'));
            break;
        default:
            $impl = $doc->createElementNS(XPDL_NS, 'Implementation');
            $impl->appendChild($doc->createElementNS(XPDL_NS, 'Task'));
            $a->appendChild($impl);
            $a->appendChild($doc->createElementNS(XPDL_NS, 'Performers'));
    }

    $a->appendChild($doc->createElementNS(XPDL_NS, 'Documentation'));
    if ($type === 'task' || $type === 'subprocess') {
        $loop = $doc->createElementNS(XPDL_NS, 'Loop');
        $loop->setAttribute('LoopType', 'None');
        $a->appendChild($loop);
    }

    $ngis = $doc->createElementNS(XPDL_NS, 'NodeGraphicsInfos');
    $ngi = $doc->createElementNS(XPDL_NS, 'NodeGraphicsInfo');
    $ngi->setAttribute('ToolId', 'BizAgi_Process_Modeler');
    $ngi->setAttribute('Height', fmtNum($h));
    $ngi->setAttribute('Width', fmtNum($w));
    $ngi->setAttribute('BorderColor', $colors[0]);
    $ngi->setAttribute('FillColor', $colors[1]);
    $ngi->setAttribute('BorderVisible', 'true');
    $coord = $doc->createElementNS(XPDL_NS, 'Coordinates');
    $coord->setAttribute('XCoordinate', fmtNum($x));
    $coord->setAttribute('YCoordinate', fmtNum($y));
    $ngi->appendChild($coord);
    $ngi->appendChild(buildFormatting($b));
    $ngis->appendChild($ngi);
    $a->appendChild($ngis);
    $a->appendChild($doc->createElementNS(XPDL_NS, 'ExtendedAttributes'));
    return $a;
}

function createActivity(Bpm $b, string $type, string $id, string $name, float $x, float $y, float $w, float $h, ?string $activitySetId): DOMElement
{
    $template = null;
    foreach ($b->xp->query('//x:Activity') as $cand) {
        if ($cand instanceof DOMElement && activityType($cand) === $type) {
            $template = $cand;
            break;
        }
    }
    if ($template instanceof DOMElement) {
        $cloned = $template->cloneNode(true);
        if (!($cloned instanceof DOMElement)) {
            throw new RuntimeException('Gagal meng-clone template activity.');
        }
        $el = $cloned;
    } else {
        $el = buildFallbackActivity($b, $type, $x, $y, $w, $h);
    }

    $el->setAttribute('Id', $id);
    $el->setAttribute('Name', $name);
    foreach (['Description', 'Documentation'] as $tag) {
        $d = childEl($el, $tag);
        if ($d) {
            $d->textContent = '';
        }
    }
    if ($type === 'subprocess') {
        $ba = childEl($el, 'BlockActivity');
        if (!$ba) {
            $ba = $b->doc->createElementNS(XPDL_NS, 'BlockActivity');
            $el->appendChild($ba);
        }
        $ba->setAttribute('ActivitySetId', (string) $activitySetId);
    }
    $ngis = childEl($el, 'NodeGraphicsInfos');
    if ($ngis) {
        $ngi = childEl($ngis, 'NodeGraphicsInfo');
        if ($ngi) {
            $ngi->setAttribute('Width', fmtNum($w));
            $ngi->setAttribute('Height', fmtNum($h));
            $coord = childEl($ngi, 'Coordinates');
            if (!$coord) {
                $coord = $b->doc->createElementNS(XPDL_NS, 'Coordinates');
                $ngi->insertBefore($coord, $ngi->firstChild);
            }
            $coord->setAttribute('XCoordinate', fmtNum($x));
            $coord->setAttribute('YCoordinate', fmtNum($y));
            if ($ngi->hasAttribute('TextX')) {
                $ngi->setAttribute('TextX', fmtNum($x));
            }
            if ($ngi->hasAttribute('TextY')) {
                $ngi->setAttribute('TextY', fmtNum($y + $h + 4));
            }
        }
    }
    return $el;
}

function createActivitySet(Bpm $b, string $id, string $name): DOMElement
{
    $template = $b->xp->query('//x:ActivitySet')->item(0);
    if ($template instanceof DOMElement) {
        $cloned = $template->cloneNode(true);
        if ($cloned instanceof DOMElement) {
            $set = $cloned;
            $set->setAttribute('Id', $id);
            $set->setAttribute('Name', $name);
            foreach (['Associations', 'Artifacts', 'Activities', 'Transitions'] as $tag) {
                $el = childEl($set, $tag);
                if ($el) {
                    while ($el->firstChild) {
                        $el->removeChild($el->firstChild);
                    }
                } else {
                    $set->appendChild($b->doc->createElementNS(XPDL_NS, $tag));
                }
            }
            return $set;
        }
    }
    $set = $b->doc->createElementNS(XPDL_NS, 'ActivitySet');
    $set->setAttribute('Id', $id);
    $set->setAttribute('Name', $name);
    foreach (['Associations', 'Artifacts', 'Activities', 'Transitions'] as $tag) {
        $set->appendChild($b->doc->createElementNS(XPDL_NS, $tag));
    }
    return $set;
}

function cmdAdd(array $args): int
{
    [$pos, $opt] = parseArgs($args);
    if (!isset($pos[0])) {
        throw new RuntimeException('Pemakaian: add <file> --type=task|start|end|gateway|subprocess --name="..." --pool="..." [--lane="..."] [--subprocess="..."] [--x= --y=]');
    }
    $b = loadBpm(resolveFile($pos[0]));
    $type = strtolower(requireOpt($opt, 'type'));
    $allowed = ['task', 'start', 'end', 'gateway', 'subprocess'];
    if (!in_array($type, $allowed, true)) {
        throw new RuntimeException('--type harus salah satu dari: ' . implode(', ', $allowed));
    }
    $name = (string) ($opt['name'] ?? '');
    if (!in_array($type, ['start', 'end'], true) && trim($name) === '') {
        throw new RuntimeException('--name wajib untuk task/gateway/subprocess.');
    }
    $sizes = [
        'task' => [90.0, 60.0],
        'subprocess' => [90.0, 60.0],
        'gateway' => [40.0, 40.0],
        'start' => [30.0, 30.0],
        'end' => [30.0, 30.0],
    ];
    [$w, $h] = $sizes[$type];

    $subSel = isset($opt['subprocess']) && $opt['subprocess'] !== true && $opt['subprocess'] !== '' ? (string) $opt['subprocess'] : null;
    $subRec = null;
    $pool = null;
    $procEl = null;
    $lane = null;
    $warning = null;
    $existingGfx = [];
    $actsEl = null;

    if ($subSel !== null) {
        if (isset($opt['lane']) && $opt['lane'] !== true && $opt['lane'] !== '') {
            throw new RuntimeException('--lane tidak berlaku untuk node di dalam sub-process (ActivitySet tidak punya lane).');
        }
        $subRec = findActivity($b, $subSel);
        $actSet = activitySetBySubprocess($b, $subRec);
        $scopeEl = $actSet['el'];
        $actsEl = $actSet['activitiesEl'];
        if (!$actsEl) {
            $actsEl = ensureChild($scopeEl, 'Activities', ['Transitions']);
        }
        $procEl = owningProcessElement($b, $scopeEl);
        $pool = $subRec['pool'];
        foreach (allActivityRecords($b) as $r) {
            if ($r['scope']['el']->isSameNode($scopeEl)) {
                $existingGfx[] = $r['gfx'];
            }
        }
        if (isset($opt['x']) || isset($opt['y'])) {
            if (!isset($opt['x'], $opt['y'])) {
                throw new RuntimeException('--x dan --y harus diberikan berdua.');
            }
            $x = (float) $opt['x'];
            $y = (float) $opt['y'];
        } else {
            [$x, $y, $warning] = placeInActivitySet($existingGfx, $w, $h);
        }
    } else {
        $pool = findPool($b, requireOpt($opt, 'pool'));
        $proc = findProcessForPool($b, $pool);
        $procEl = $proc['el'];
        $actsEl = ensureChild($procEl, 'Activities', ['Transitions', 'ExtendedAttributes']);

        if (isset($opt['lane']) && $opt['lane'] !== true && $opt['lane'] !== '') {
            $lane = findLane($pool, (string) $opt['lane']);
        } elseif ($pool['lanes'] && !isset($opt['x']) && !isset($opt['y'])) {
            $laneNames = implode(', ', array_map(fn($l) => $l['name'], $pool['lanes']));
            throw new RuntimeException("Pool \"{$pool['name']}\" punya lane; tentukan --lane (atau --x/--y eksplisit). Lane: $laneNames");
        }

        if (isset($opt['x']) || isset($opt['y'])) {
            if (!isset($opt['x'], $opt['y'])) {
                throw new RuntimeException('--x dan --y harus diberikan berdua.');
            }
            $x = (float) $opt['x'];
            $y = (float) $opt['y'];
            if ($lane === null && $pool['lanes']) {
                $lane = laneOf($pool, ['x' => $x, 'y' => $y, 'width' => $w, 'height' => $h]);
            }
        } else {
            if ($lane !== null) {
                $rect = laneRect($pool, $lane);
                $label = 'Lane "' . $lane['name'] . '"';
                foreach (allActivityRecords($b) as $r) {
                    if ($r['pool'] && $r['pool']['id'] === $pool['id'] && $r['scope']['type'] === 'process' && $r['lane'] && $r['lane']['id'] === $lane['id']) {
                        $existingGfx[] = $r['gfx'];
                    }
                }
            } else {
                $rect = $pool['gfx'];
                if ($rect['width'] <= 0) {
                    $rect['width'] = 700.0;
                }
                if ($rect['height'] <= 0) {
                    $rect['height'] = 350.0;
                }
                $label = 'Pool "' . $pool['name'] . '"';
                foreach (allActivityRecords($b) as $r) {
                    if ($r['pool'] && $r['pool']['id'] === $pool['id'] && $r['scope']['type'] === 'process') {
                        $existingGfx[] = $r['gfx'];
                    }
                }
            }
            [$x, $y, $warning] = placeInRect($rect, $w, $h, $existingGfx, $label);
        }
    }

    $id = isset($opt['id']) && $opt['id'] !== true ? (string) $opt['id'] : guidv4();
    $setId = null;
    if ($type === 'subprocess') {
        $setsEl = ensureChild($procEl, 'ActivitySets', ['DataInputOutputs', 'Activities', 'Transitions', 'ExtendedAttributes']);
        $setId = $id;
        $setsEl->appendChild(createActivitySet($b, $setId, $name));
    }
    $act = createActivity($b, $type, $id, $name, $x, $y, $w, $h, $setId);
    $actsEl->appendChild($act);
    saveBpm($b);

    $laneName = $lane['name'] ?? null;
    $poolName = $pool['name'] ?? null;
    $subName = $subRec['name'] ?? null;
    if (isset($opt['json'])) {
        outJson([
            'ok' => true,
            'action' => 'add',
            'file' => $b->path,
            'id' => $id,
            'type' => $type,
            'name' => $name,
            'pool' => $poolName,
            'lane' => $laneName,
            'subprocess' => $subName,
            'x' => $x,
            'y' => $y,
            'warning' => $warning,
        ]);
    } else {
        echo "Added $type \"$name\" id=$id";
        if ($poolName !== null && $subName === null) {
            echo " pool=$poolName";
        }
        if ($laneName !== null) {
            echo " lane=$laneName";
        }
        if ($subName !== null) {
            echo " subprocess=\"$subName\"";
        }
        echo ' x=' . fmtNum($x) . ' y=' . fmtNum($y) . "\n";
        if ($warning !== null) {
            echo "Warning: $warning\n";
        }
        echo "Backup: {$b->path}.bak\n";
    }
    return 0;
}

function cmdRename(array $args): int
{
    [$pos, $opt] = parseArgs($args);
    if (count($pos) < 2) {
        throw new RuntimeException('Pemakaian: rename <file> <node> [--name="..."] [--description="..."] [--documentation="..."]');
    }
    $b = loadBpm(resolveFile($pos[0]));
    $rec = findActivity($b, $pos[1]);
    $changed = [];
    if (array_key_exists('name', $opt)) {
        $rec['el']->setAttribute('Name', (string) $opt['name']);
        $changed[] = 'name';
    }
    if (array_key_exists('description', $opt)) {
        $d = childEl($rec['el'], 'Description');
        if (!$d) {
            $d = $b->doc->createElementNS(XPDL_NS, 'Description');
            $rec['el']->insertBefore($d, $rec['el']->firstChild);
        }
        $d->textContent = (string) $opt['description'];
        $changed[] = 'description';
    }
    if (array_key_exists('documentation', $opt)) {
        $d = childEl($rec['el'], 'Documentation');
        if (!$d) {
            $d = $b->doc->createElementNS(XPDL_NS, 'Documentation');
            $rec['el']->appendChild($d);
        }
        $d->textContent = (string) $opt['documentation'];
        $changed[] = 'documentation';
    }
    if (!$changed) {
        throw new RuntimeException('Tidak ada perubahan; berikan --name, --description, atau --documentation.');
    }
    saveBpm($b);
    if (isset($opt['json'])) {
        outJson(['ok' => true, 'action' => 'rename', 'file' => $b->path, 'id' => $rec['id'], 'changed' => $changed, 'name' => $rec['el']->getAttribute('Name')]);
    } else {
        echo 'Updated {' . substr($rec['id'], 0, 8) . "} " . implode(', ', $changed) . " -> \"{$rec['el']->getAttribute('Name')}\"\n";
        echo "Backup: {$b->path}.bak\n";
    }
    return 0;
}

function cmdDelete(array $args): int
{
    [$pos, $opt] = parseArgs($args);
    if (count($pos) < 2) {
        throw new RuntimeException('Pemakaian: delete <file> <node>');
    }
    $b = loadBpm(resolveFile($pos[0]));
    $rec = findActivity($b, $pos[1]);
    $id = $rec['id'];
    $removedFlows = 0;
    $transEl = $rec['scope']['transitionsEl'];
    if ($transEl) {
        foreach (childEls($transEl, 'Transition') as $tr) {
            if ($tr->getAttribute('From') === $id || $tr->getAttribute('To') === $id) {
                $transEl->removeChild($tr);
                $removedFlows++;
            }
        }
    }
    $removedSet = false;
    if ($rec['type'] === 'subprocess') {
        $ba = childEl($rec['el'], 'BlockActivity');
        $setId = $ba?->getAttribute('ActivitySetId');
        if ($setId) {
            foreach ($b->xp->query('//x:ActivitySet') as $as) {
                if ($as instanceof DOMElement && $as->getAttribute('Id') === $setId) {
                    $as->parentNode?->removeChild($as);
                    $removedSet = true;
                    break;
                }
            }
        }
    }
    $rec['el']->parentNode?->removeChild($rec['el']);

    $removedMessageFlows = 0;
    foreach ($b->xp->query('/x:Package/x:MessageFlows/x:MessageFlow') as $mf) {
        if ($mf instanceof DOMElement && ($mf->getAttribute('Source') === $id || $mf->getAttribute('Target') === $id)) {
            $mf->parentNode?->removeChild($mf);
            $removedMessageFlows++;
        }
    }
    saveBpm($b);

    if (isset($opt['json'])) {
        outJson([
            'ok' => true,
            'action' => 'delete',
            'file' => $b->path,
            'id' => $id,
            'name' => $rec['name'],
            'removed_flows' => $removedFlows,
            'removed_activity_set' => $removedSet,
            'removed_message_flows' => $removedMessageFlows,
        ]);
    } else {
        echo "Deleted node \"{$rec['name']}\" id=$id (flows removed: $removedFlows" . ($removedSet ? ', activity set removed' : '') . ")\n";
        echo "Backup: {$b->path}.bak\n";
    }
    return 0;
}

function rectAnchor(array $r, float $tx, float $ty): array
{
    $cx = $r['x'] + $r['width'] / 2;
    $cy = $r['y'] + $r['height'] / 2;
    $dx = $tx - $cx;
    $dy = $ty - $cy;
    if (abs($dx) < 0.0001 && abs($dy) < 0.0001) {
        return [$cx, $cy];
    }
    $sx = abs($dx) > 0.0001 ? ($r['width'] / 2) / abs($dx) : PHP_FLOAT_MAX;
    $sy = abs($dy) > 0.0001 ? ($r['height'] / 2) / abs($dy) : PHP_FLOAT_MAX;
    $s = min($sx, $sy);
    return [$cx + $dx * $s, $cy + $dy * $s];
}

function edgePoints(array $a, array $b): array
{
    $acx = $a['x'] + $a['width'] / 2;
    $acy = $a['y'] + $a['height'] / 2;
    $bcx = $b['x'] + $b['width'] / 2;
    $bcy = $b['y'] + $b['height'] / 2;
    return [rectAnchor($a, $bcx, $bcy), rectAnchor($b, $acx, $acy)];
}

function setConnectorPoints(Bpm $b, DOMElement $el, array $fromGfx, array $toGfx): void
{
    $cgi = childEl($el, 'ConnectorGraphicsInfos');
    if (!$cgi) {
        $cgi = $b->doc->createElementNS(XPDL_NS, 'ConnectorGraphicsInfos');
        $before = childEl($el, 'ExtendedAttributes');
        if ($before) {
            $el->insertBefore($cgi, $before);
        } else {
            $el->appendChild($cgi);
        }
    }
    $infos = childEls($cgi, 'ConnectorGraphicsInfo');
    $info = $infos[0] ?? null;
    for ($i = 1; $i < count($infos); $i++) {
        $cgi->removeChild($infos[$i]);
    }
    if (!$info) {
        $info = $b->doc->createElementNS(XPDL_NS, 'ConnectorGraphicsInfo');
        $info->appendChild(buildFormatting($b));
        $cgi->appendChild($info);
    }
    $info->removeAttribute('FromPort');
    $info->removeAttribute('ToPort');
    foreach (childEls($info, 'Coordinates') as $c) {
        $info->removeChild($c);
    }
    [$p1, $p2] = edgePoints($fromGfx, $toGfx);
    foreach ([$p1, $p2] as $pt) {
        $c = $b->doc->createElementNS(XPDL_NS, 'Coordinates');
        $c->setAttribute('XCoordinate', fmtNum($pt[0]));
        $c->setAttribute('YCoordinate', fmtNum($pt[1]));
        $info->appendChild($c);
    }
    if ($info->hasAttribute('TextX')) {
        $info->setAttribute('TextX', fmtNum(($p1[0] + $p2[0]) / 2));
    }
    if ($info->hasAttribute('TextY')) {
        $info->setAttribute('TextY', fmtNum(($p1[1] + $p2[1]) / 2));
    }
}

function buildFallbackMessageFlow(Bpm $b): DOMElement
{
    $doc = $b->doc;
    $mf = $doc->createElementNS(XPDL_NS, 'MessageFlow');
    $cgi = $doc->createElementNS(XPDL_NS, 'ConnectorGraphicsInfos');
    $info = $doc->createElementNS(XPDL_NS, 'ConnectorGraphicsInfo');
    $info->setAttribute('ToolId', 'BizAgi_Process_Modeler');
    $info->setAttribute('BorderColor', '-16777216');
    $info->appendChild(buildFormatting($b));
    $cgi->appendChild($info);
    $mf->appendChild($cgi);
    $ea = $doc->createElementNS(XPDL_NS, 'ExtendedAttributes');
    $attr = $doc->createElementNS(XPDL_NS, 'ExtendedAttribute');
    $attr->setAttribute('Name', 'RuntimeProperties');
    $attr->setAttribute('Value', '{}');
    $ea->appendChild($attr);
    $mf->appendChild($ea);
    return $mf;
}

function buildFallbackTransition(Bpm $b): DOMElement
{
    $doc = $b->doc;
    $tr = $doc->createElementNS(XPDL_NS, 'Transition');
    $tr->appendChild($doc->createElementNS(XPDL_NS, 'Condition'));
    $tr->appendChild($doc->createElementNS(XPDL_NS, 'Description'));
    $cgi = $doc->createElementNS(XPDL_NS, 'ConnectorGraphicsInfos');
    $info = $doc->createElementNS(XPDL_NS, 'ConnectorGraphicsInfo');
    $info->setAttribute('ToolId', 'BizAgi_Process_Modeler');
    $info->setAttribute('BorderColor', '-16777216');
    $info->appendChild(buildFormatting($b));
    $cgi->appendChild($info);
    $tr->appendChild($cgi);
    $tr->appendChild($doc->createElementNS(XPDL_NS, 'ExtendedAttributes'));
    return $tr;
}

function cmdConnect(array $args): int
{
    [$pos, $opt] = parseArgs($args);
    if (!isset($pos[0])) {
        throw new RuntimeException('Pemakaian: connect <file> --from=<node> --to=<node> [--label="..."]');
    }
    $b = loadBpm(resolveFile($pos[0]));
    $from = findActivity($b, requireOpt($opt, 'from'));
    $to = findActivity($b, requireOpt($opt, 'to'));
    if ($from['id'] === $to['id']) {
        throw new RuntimeException('Tidak bisa connect node ke dirinya sendiri.');
    }
    if (!$from['scope']['el']->isSameNode($to['scope']['el'])) {
        throw new RuntimeException('Node berada di scope berbeda (pool/process/activity-set berbeda). Lintas pool memakai `message-connect` (Message Flow).');
    }
    $scope = $from['scope'];
    $transEl = $scope['transitionsEl'];
    if (!$transEl) {
        $transEl = ensureChild($scope['el'], 'Transitions', ['ExtendedAttributes']);
    }
    foreach (childEls($transEl, 'Transition') as $tr) {
        if ($tr->getAttribute('From') === $from['id'] && $tr->getAttribute('To') === $to['id']) {
            throw new RuntimeException('Transisi dari node ini ke node tujuan sudah ada: {' . substr($tr->getAttribute('Id'), 0, 8) . '}.');
        }
    }

    $tpl = $b->xp->query('//x:Transition')->item(0);
    $trEl = $tpl instanceof DOMElement ? $tpl->cloneNode(true) : buildFallbackTransition($b);
    if (!($trEl instanceof DOMElement)) {
        throw new RuntimeException('Gagal membuat elemen Transition.');
    }
    $tid = isset($opt['id']) && $opt['id'] !== true ? (string) $opt['id'] : guidv4();
    $trEl->setAttribute('Id', $tid);
    $trEl->setAttribute('From', $from['id']);
    $trEl->setAttribute('To', $to['id']);
    $label = array_key_exists('label', $opt) ? (string) $opt['label'] : '';
    if ($label !== '') {
        $trEl->setAttribute('Name', $label);
    } else {
        $trEl->removeAttribute('Name');
    }
    $desc = childEl($trEl, 'Description');
    if ($desc) {
        $desc->textContent = '';
    }
    $cond = childEl($trEl, 'Condition');
    if (!$cond) {
        $cond = $b->doc->createElementNS(XPDL_NS, 'Condition');
        $trEl->insertBefore($cond, $trEl->firstChild);
    }
    $isCond = $from['type'] === 'gateway' || (isset($opt['condition']) && filter_var($opt['condition'], FILTER_VALIDATE_BOOLEAN));
    while ($cond->firstChild) {
        $cond->removeChild($cond->firstChild);
    }
    if ($isCond) {
        $cond->setAttribute('Type', 'CONDITION');
        $expr = $b->doc->createElementNS(XPDL_NS, 'Expression');
        if (isset($opt['expression']) && $opt['expression'] !== true) {
            $expr->textContent = (string) $opt['expression'];
        }
        $cond->appendChild($expr);
    } else {
        $cond->removeAttribute('Type');
    }

    setConnectorPoints($b, $trEl, $from['gfx'], $to['gfx']);

    $transEl->appendChild($trEl);
    saveBpm($b);

    if (isset($opt['json'])) {
        outJson([
            'ok' => true,
            'action' => 'connect',
            'file' => $b->path,
            'id' => $tid,
            'from' => ['id' => $from['id'], 'name' => $from['name']],
            'to' => ['id' => $to['id'], 'name' => $to['name']],
            'label' => $label !== '' ? $label : null,
        ]);
    } else {
        echo "Connected [{$from['name']}] -> [{$to['name']}]" . ($label !== '' ? " label=\"$label\"" : '') . " id=$tid\n";
        echo "Backup: {$b->path}.bak\n";
    }
    return 0;
}

function cmdDisconnect(array $args): int
{
    [$pos, $opt] = parseArgs($args);
    if (!isset($pos[0])) {
        throw new RuntimeException('Pemakaian: disconnect <file> --from=<node> --to=<node>');
    }
    $b = loadBpm(resolveFile($pos[0]));
    $from = findActivity($b, requireOpt($opt, 'from'));
    $to = findActivity($b, requireOpt($opt, 'to'));
    $transEl = $from['scope']['transitionsEl'];
    $removed = 0;
    if ($transEl) {
        foreach (childEls($transEl, 'Transition') as $tr) {
            if ($tr->getAttribute('From') === $from['id'] && $tr->getAttribute('To') === $to['id']) {
                $transEl->removeChild($tr);
                $removed++;
            }
        }
    }
    if ($removed === 0) {
        throw new RuntimeException('Transisi dari node asal ke node tujuan tidak ditemukan.');
    }
    saveBpm($b);
    if (isset($opt['json'])) {
        outJson(['ok' => true, 'action' => 'disconnect', 'file' => $b->path, 'from' => $from['id'], 'to' => $to['id'], 'removed' => $removed]);
    } else {
        echo "Disconnected [{$from['name']}] -> [{$to['name']}] ($removed flow(s) removed)\n";
        echo "Backup: {$b->path}.bak\n";
    }
    return 0;
}

function cmdMessageConnect(array $args): int
{
    [$pos, $opt] = parseArgs($args);
    if (!isset($pos[0])) {
        throw new RuntimeException('Pemakaian: message-connect <file> --from=<node|pool> --to=<node|pool> [--label="..."] [--id=...] [--json]');
    }
    $b = loadBpm(resolveFile($pos[0]));
    $from = findEndpoint($b, requireOpt($opt, 'from'));
    $to = findEndpoint($b, requireOpt($opt, 'to'));
    if ($from['id'] === $to['id']) {
        throw new RuntimeException('Source dan Target sama; message flow tidak bisa menunjuk ke dirinya sendiri.');
    }
    $label = array_key_exists('label', $opt) ? (string) $opt['label'] : '';
    $package = $b->xp->query('/x:Package')->item(0);
    if (!($package instanceof DOMElement)) {
        throw new RuntimeException('Package tidak ditemukan.');
    }
    $flowsEl = childEl($package, 'MessageFlows');
    if (!$flowsEl) {
        $flowsEl = $b->doc->createElementNS(XPDL_NS, 'MessageFlows');
        $before = childEl($package, 'WorkflowProcesses') ?? childEl($package, 'ExtendedAttributes');
        if ($before) {
            $package->insertBefore($flowsEl, $before);
        } else {
            $package->appendChild($flowsEl);
        }
    }
    foreach (childEls($flowsEl, 'MessageFlow') as $mf) {
        if ($mf->getAttribute('Source') === $from['id'] && $mf->getAttribute('Target') === $to['id'] && $mf->getAttribute('Name') === $label) {
            throw new RuntimeException('Message flow yang sama sudah ada: {' . substr($mf->getAttribute('Id'), 0, 8) . '}.');
        }
    }
    $tpl = $b->xp->query('//x:MessageFlow')->item(0);
    $mfEl = $tpl instanceof DOMElement ? $tpl->cloneNode(true) : buildFallbackMessageFlow($b);
    if (!($mfEl instanceof DOMElement)) {
        throw new RuntimeException('Gagal membuat elemen MessageFlow.');
    }
    $mid = isset($opt['id']) && $opt['id'] !== true ? (string) $opt['id'] : guidv4();
    $mfEl->setAttribute('Id', $mid);
    $mfEl->setAttribute('Source', $from['id']);
    $mfEl->setAttribute('Target', $to['id']);
    if ($label !== '') {
        $mfEl->setAttribute('Name', $label);
    } else {
        $mfEl->removeAttribute('Name');
    }
    setConnectorPoints($b, $mfEl, $from['gfx'], $to['gfx']);
    $flowsEl->appendChild($mfEl);
    saveBpm($b);

    if (isset($opt['json'])) {
        outJson([
            'ok' => true,
            'action' => 'message-connect',
            'file' => $b->path,
            'id' => $mid,
            'source' => ['kind' => $from['kind'], 'id' => $from['id'], 'name' => $from['name']],
            'target' => ['kind' => $to['kind'], 'id' => $to['id'], 'name' => $to['name']],
            'label' => $label !== '' ? $label : null,
        ]);
    } else {
        echo "Message flow connected [{$from['kind']}:{$from['name']}] - - > [{$to['kind']}:{$to['name']}]" . ($label !== '' ? " \"$label\"" : '') . " id=$mid\n";
        echo "Backup: {$b->path}.bak\n";
    }
    return 0;
}

function cmdMessageDisconnect(array $args): int
{
    [$pos, $opt] = parseArgs($args);
    if (!isset($pos[0])) {
        throw new RuntimeException('Pemakaian: message-disconnect <file> --from=<node|pool> --to=<node|pool> [--label="..."] [--json]');
    }
    $b = loadBpm(resolveFile($pos[0]));
    $from = findEndpoint($b, requireOpt($opt, 'from'));
    $to = findEndpoint($b, requireOpt($opt, 'to'));
    $labelFilter = array_key_exists('label', $opt) ? (string) $opt['label'] : null;
    $flows = [];
    foreach ($b->xp->query('/x:Package/x:MessageFlows/x:MessageFlow') as $mf) {
        if ($mf instanceof DOMElement) {
            $flows[] = $mf;
        }
    }
    $removed = 0;
    foreach ($flows as $mf) {
        if ($mf->getAttribute('Source') === $from['id'] && $mf->getAttribute('Target') === $to['id']) {
            if ($labelFilter !== null && $mf->getAttribute('Name') !== $labelFilter) {
                continue;
            }
            $mf->parentNode?->removeChild($mf);
            $removed++;
        }
    }
    if ($removed === 0) {
        throw new RuntimeException('Message flow dari endpoint asal ke endpoint tujuan tidak ditemukan.');
    }
    saveBpm($b);
    if (isset($opt['json'])) {
        outJson(['ok' => true, 'action' => 'message-disconnect', 'file' => $b->path, 'from' => $from['id'], 'to' => $to['id'], 'removed' => $removed]);
    } else {
        echo "Disconnected message flow [{$from['name']}] - - > [{$to['name']}] ($removed removed)\n";
        echo "Backup: {$b->path}.bak\n";
    }
    return 0;
}

function cmdMessageRename(array $args): int
{
    [$pos, $opt] = parseArgs($args);
    if (count($pos) < 2) {
        throw new RuntimeException('Pemakaian: message-rename <file> <message-flow> --name="..." [--json]');
    }
    $b = loadBpm(resolveFile($pos[0]));
    $mf = findMessageFlow($b, $pos[1]);
    if (!array_key_exists('name', $opt)) {
        throw new RuntimeException('Berikan --name="..." untuk message flow.');
    }
    $name = (string) $opt['name'];
    if ($name !== '') {
        $mf->setAttribute('Name', $name);
    } else {
        $mf->removeAttribute('Name');
    }
    saveBpm($b);
    if (isset($opt['json'])) {
        outJson(['ok' => true, 'action' => 'message-rename', 'file' => $b->path, 'id' => $mf->getAttribute('Id'), 'name' => $name]);
    } else {
        echo 'Renamed message flow {' . substr($mf->getAttribute('Id'), 0, 8) . "} -> \"$name\"\n";
        echo "Backup: {$b->path}.bak\n";
    }
    return 0;
}

function cmdRenamePool(array $args): int
{
    [$pos, $opt] = parseArgs($args);
    if (count($pos) < 2) {
        throw new RuntimeException('Pemakaian: rename-pool <file> <pool> --name="..." [--json]');
    }
    $b = loadBpm(resolveFile($pos[0]));
    $pool = findPool($b, $pos[1]);
    $name = (string) requireOpt($opt, 'name');
    if (trim($name) === '') {
        throw new RuntimeException('--name tidak boleh kosong.');
    }
    $old = $pool['name'];
    $pool['el']->setAttribute('Name', $name);
    $procRenamed = false;
    foreach (getProcesses($b) as $proc) {
        if ($proc['id'] === $pool['process']) {
            $proc['el']->setAttribute('Name', $name);
            $procRenamed = true;
            break;
        }
    }
    saveBpm($b);
    if (isset($opt['json'])) {
        outJson(['ok' => true, 'action' => 'rename-pool', 'file' => $b->path, 'id' => $pool['id'], 'from' => $old, 'name' => $name, 'process_renamed' => $procRenamed]);
    } else {
        echo "Renamed pool \"$old\" -> \"$name\"" . ($procRenamed ? ' (WorkflowProcess ikut di-rename)' : '') . "\n";
        echo "Backup: {$b->path}.bak\n";
    }
    return 0;
}

function cmdRenameLane(array $args): int
{
    [$pos, $opt] = parseArgs($args);
    if (count($pos) < 2) {
        throw new RuntimeException('Pemakaian: rename-lane <file> <lane> [--pool="..."] --name="..." [--json]');
    }
    $b = loadBpm(resolveFile($pos[0]));
    $poolSel = isset($opt['pool']) && $opt['pool'] !== true && $opt['pool'] !== '' ? (string) $opt['pool'] : null;
    $match = findLaneWithPool($b, $pos[1], $poolSel);
    $name = (string) requireOpt($opt, 'name');
    if (trim($name) === '') {
        throw new RuntimeException('--name tidak boleh kosong.');
    }
    $old = $match['lane']['name'];
    $match['lane']['el']->setAttribute('Name', $name);
    saveBpm($b);
    if (isset($opt['json'])) {
        outJson(['ok' => true, 'action' => 'rename-lane', 'file' => $b->path, 'id' => $match['lane']['id'], 'pool' => $match['pool']['name'], 'from' => $old, 'name' => $name]);
    } else {
        echo "Renamed lane \"$old\" -> \"$name\" in pool \"{$match['pool']['name']}\"\n";
        echo "Backup: {$b->path}.bak\n";
    }
    return 0;
}

function cmdMove(array $args): int
{
    [$pos, $opt] = parseArgs($args);
    if (count($pos) < 2) {
        throw new RuntimeException('Pemakaian: move <file> <node> --x=<num> --y=<num>');
    }
    $x = (float) requireOpt($opt, 'x');
    $y = (float) requireOpt($opt, 'y');
    $b = loadBpm(resolveFile($pos[0]));
    $rec = findActivity($b, $pos[1]);
    $el = $rec['el'];
    $ngis = childEl($el, 'NodeGraphicsInfos');
    $ngi = $ngis ? childEl($ngis, 'NodeGraphicsInfo') : null;
    if (!$ngi) {
        throw new RuntimeException('Node tidak punya NodeGraphicsInfo.');
    }
    $coord = childEl($ngi, 'Coordinates');
    if (!$coord) {
        $coord = $b->doc->createElementNS(XPDL_NS, 'Coordinates');
        $ngi->insertBefore($coord, $ngi->firstChild);
    }
    $coord->setAttribute('XCoordinate', fmtNum($x));
    $coord->setAttribute('YCoordinate', fmtNum($y));
    if ($ngi->hasAttribute('TextX')) {
        $ngi->setAttribute('TextX', fmtNum($x));
    }
    if ($ngi->hasAttribute('TextY')) {
        $ngi->setAttribute('TextY', fmtNum($y + $rec['gfx']['height'] + 4));
    }

    $gfxById = [];
    foreach (allActivityRecords($b) as $r) {
        $gfxById[$r['id']] = $r['gfx'];
    }
    $updatedFlows = 0;
    $transEl = $rec['scope']['transitionsEl'];
    if ($transEl) {
        foreach (childEls($transEl, 'Transition') as $tr) {
            $fromId = $tr->getAttribute('From');
            $toId = $tr->getAttribute('To');
            if ($fromId !== $rec['id'] && $toId !== $rec['id']) {
                continue;
            }
            if (!isset($gfxById[$fromId], $gfxById[$toId])) {
                continue;
            }
            setConnectorPoints($b, $tr, $gfxById[$fromId], $gfxById[$toId]);
            $updatedFlows++;
        }
    }
    $endpointGfx = $gfxById;
    foreach (getPools($b) as $p) {
        $endpointGfx[$p['id']] = $p['gfx'];
    }
    $updatedMessageFlows = 0;
    $messageFlows = [];
    foreach ($b->xp->query('/x:Package/x:MessageFlows/x:MessageFlow') as $mf) {
        if ($mf instanceof DOMElement) {
            $messageFlows[] = $mf;
        }
    }
    foreach ($messageFlows as $mf) {
        $src = $mf->getAttribute('Source');
        $dst = $mf->getAttribute('Target');
        if ($src !== $rec['id'] && $dst !== $rec['id']) {
            continue;
        }
        if (!isset($endpointGfx[$src], $endpointGfx[$dst])) {
            continue;
        }
        setConnectorPoints($b, $mf, $endpointGfx[$src], $endpointGfx[$dst]);
        $updatedMessageFlows++;
    }
    saveBpm($b);

    $lane = ($rec['scope']['type'] === 'process' && $rec['pool']) ? laneOf($rec['pool'], ['x' => $x, 'y' => $y, 'width' => $rec['gfx']['width'], 'height' => $rec['gfx']['height']]) : null;
    if (isset($opt['json'])) {
        outJson([
            'ok' => true,
            'action' => 'move',
            'file' => $b->path,
            'id' => $rec['id'],
            'x' => $x,
            'y' => $y,
            'lane' => $lane['name'] ?? null,
            'updated_flows' => $updatedFlows,
            'updated_message_flows' => $updatedMessageFlows,
        ]);
    } else {
        echo "Moved \"{$rec['name']}\" {" . substr($rec['id'], 0, 8) . "} to x=" . fmtNum($x) . ' y=' . fmtNum($y) . ($lane ? " lane={$lane['name']}" : '') . " (flows updated: $updatedFlows)\n";
        echo "Backup: {$b->path}.bak\n";
    }
    return 0;
}
