"""Run the packaged regressions using Python's standard library and the specified PHP CLI."""
import argparse
import os
from pathlib import Path
import subprocess
import sys


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php', default='php', help='PHP CLI executable with mbstring')
    options = parser.parse_args()
    root = Path(__file__).resolve().parent
    prompt, = (root / 'prompt').glob('*.txt')
    env = os.environ.copy()
    env.pop('BAGANRIKI_PREDICTION_EXPECTED_DIR', None)
    env.pop('PYTHONOPTIMIZE', None)

    def run(*command, capture=False):
        result = subprocess.run(list(map(str, command)), cwd=root, env=env,
                                check=True, text=True, stdout=subprocess.PIPE if capture else None)
        return result.stdout

    print(run(options.php, '-r', "if(!extension_loaded('mbstring')){fwrite(STDERR,'mbstring required');exit(1);}echo PHP_VERSION;", capture=True), flush=True)
    modules = sorted((root / 'work').glob('*.php'))
    for module in modules:
        run(options.php, '-l', module, capture=True)
    print(f'PHP syntax OK ({len(modules)} files)', flush=True)
    for test in sorted((root / 'tests').glob('*.php')):
        print(test.name, flush=True)
        run(options.php, test)
    run(options.php, root / 'tests' / 'freeze_batches.php', '--submitted-w2')
    run(sys.executable, root / 'tests' / 'archived_display.py', '--php', options.php)
    run(sys.executable, root / 'tests' / 'spec.py', prompt, '--self-test')
    run(sys.executable, root / 'tests' / 'source_reconstruction.py')
    run(sys.executable, root / 'tests' / 'historical.py', '--prompt', prompt,
        '--sources', root / 'sources', '--archives', root / 'archives')
    print('PASS: all packaged checks', flush=True)


if __name__ == '__main__':
    main()
