"""Verify the two frozen-input restore paths, ranks, market values and the saved past-run examples."""
import argparse
from collections import Counter
from decimal import Decimal
import json
from pathlib import Path, PurePosixPath
import subprocess
from zipfile import ZipFile


FIELDS = {'win_odds_6': ('win_odds', 6), 'win_odds_21': ('win_odds', 21),
          'place_min_6': ('place_min', 6), 'place_max_6': ('place_max', 6)}
ROLES = ('1st', '2nd')
PAST = {'12': '2026-06-14 着順未確認、2026-05-10 6着、2025-12-07 12着',
        '15': '2026-10-11 着順未確認、2026-06-30 4着、2026-06-04 2着'}


def require(test, context):
    if not test:
        raise ValueError(context)


def expected_prices(wire, horse):
    prices = {}
    for key, (field, slot) in FIELDS.items():
        # In the November archive, these canonical IDs and the stored indexes independently agree.
        ref = f'h{horse}_{key}'
        row = wire['source_registry'].get(ref)
        refs = wire['input_indices'].get(f'horse/{horse}/{field}/{slot}', [])
        require(refs == ([ref] if row is not None else []), (wire['race_id'], horse, key, 'index'))
        if row is not None:
            require((row['horse_nos'], row['race_id'], row['field'], row['slot_offset'])
                    == ([horse], wire['race_id'], field, slot), (wire['race_id'], horse, key, 'source identity'))
        prices[key] = None if row is None or row['value'] is None else Decimal(str(row['value']))
    return prices


def past_line(wire, number):
    # All dated rows in this archive are historical and strictly newest first. A blank
    # finishing position is retained even when the next older event has a known finish.
    runs = []
    registry = wire['source_registry']
    for slot in (1, 2, 3):
        value = lambda field: registry.get(f'h{number}_past_{field}_{slot}', {}).get('value')
        date, finish, size = value('date'), value('finish'), value('num_horses')
        if date is None:
            require(finish is None and size is None, (wire['race_id'], number, slot, 'unexpected undated run'))
            continue
        require(slot == len(runs)+1 and date.replace('-', '') < wire['race_id'][:8]
                and (not runs or date < runs[-1][0]), (wire['race_id'], number, slot, 'previous run order'))
        require(finish is None or isinstance(finish, int) and 1 <= finish <= size,
                (wire['race_id'], number, slot, 'previous finish'))
        runs.append((date, finish))
    if not runs:
        return '', 0
    if all(finish is not None for _, finish in runs):
        line = '近' + str(len(runs)) + '走 ' + '・'.join(f'{finish}着' for _, finish in runs)
    else:
        line = '、'.join(date + ' ' + ('着順未確認' if finish is None else f'{finish}着') for date, finish in runs)
    return line + '。', len(runs)


def verify(php, source, archive):
    helper = Path(__file__).resolve().parent / 'helpers' / 'archived_display.php'
    roles, race_hashes, counts = set(), {}, Counter()
    horses = set()
    with ZipFile(archive) as replay:
        for name in sorted(replay.namelist()):
            member = PurePosixPath(name)
            if member.name not in {f'00_frozen_input_{r}.json' for r in ROLES}:
                continue
            race = member.parent.name
            role = member.stem.split('_')[-1]
            context = f'{race} {role}'
            require((race, role) not in roles, context + ' duplicate frozen input')
            roles.add((race, role))
            raw = replay.read(name)
            wire = json.loads(raw, parse_float=Decimal)
            command = [php, str(helper), str(source), race, role]
            payload = raw
            if role == '1st':
                peer = replay.read(str(member.with_name('00_frozen_input_2nd.json')))
                command.append('--with-peer')
                payload = str(len(raw)).encode('ascii') + b'\n' + raw + peer
            result = subprocess.run(command, input=payload, capture_output=True)
            if result.returncode:
                message = (result.stderr or result.stdout).decode(errors='replace').strip()
                raise RuntimeError(f'{context}: PHP returned {result.returncode}: {message[:1600]}')
            view = json.loads(result.stdout, parse_float=Decimal)
            saved_hash = wire['snapshot_hash']
            require(view['hash'] == saved_hash == race_hashes.setdefault(race, saved_hash), context + ' common hash')
            if role == '1st':
                require(view['saved_pair_hash'] == saved_hash, context + ' saved-freeze content check')
                counts['saved_pairs'] += 1
            runner_rows = wire['runners']
            require(wire['N'] == len(runner_rows) == len(view['rows']), context + ' runner count')
            for row in runner_rows:
                no = row['horse_no']
                horses.add((race, no))
                actual = view['rows'][str(no)]
                require(actual['rank'] == row['win_rank'], (context, no, 'rank'))
                require(actual['odds'] == expected_prices(wire, no), (context, no, 'market values'))
                expected_past, run_count = past_line(wire, no)
                require(view['past'][str(no)] == expected_past, (context, no, 'previous run text'))
                counts['display_past'] += 1
                counts['past_records'] += run_count
                counts['ranks'] += 1
                counts['market'] += len(FIELDS)
            if race == '20261108-3-03-2-11':
                for no, text in PAST.items():
                    require(text in view['past'][no], (context, no, 'past run dates'))
                    counts['past'] += 1
    require(len(race_hashes) == 15 and roles == {(r, k) for r in race_hashes for k in ROLES}, 'missing races or roles')
    require(len(horses) == 207 and counts == {'ranks': 414, 'market': 1656, 'past': 4,
            'display_past': 414, 'past_records': 916, 'saved_pairs': 15}, (len(horses), counts))
    print('PASS archived display: 15 races, 30 role inputs, both hash-verified restore paths, '
          '15 saved-freeze pairs matched their seals (content only), 207 unique runners, 414 ranks, 1656 market fields, 414 past-run displays (916 source rows), 4 dated examples')


if __name__ == '__main__':
    root = Path(__file__).resolve().parents[1]
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php', default='php')
    parser.add_argument('--source', type=Path, default=root / 'work')
    parser.add_argument('--archive', type=Path, default=root / 'archives' / 'replay-1108.zip')
    args = parser.parse_args()
    verify(args.php, args.source.resolve(), args.archive.resolve())
