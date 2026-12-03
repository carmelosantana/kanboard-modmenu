import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

test('ownership CI checks pull requests and pushes to main and rejects skipped cases', () => {
    const workflow = readFileSync(new URL('../../.github/workflows/ownership.yml', import.meta.url), 'utf8');

    assert.match(workflow, /^on:\n  pull_request:\n  push:\n    branches: \[main\]$/m);

    const actions = [...workflow.matchAll(/^ +(?:- )?uses: (.*)$/gm)].map((match) => match[1]);
    assert.ok(actions.length > 0, 'expected pinned actions');
    for (const action of actions) {
        assert.match(action, /^[\w./-]+@[0-9a-f]{40}(?: +#.*)?$/);
    }
    assert.match(workflow, /^          repository: carmelosantana\/kanboard-plugin-ci\n          ref: 53ad747892fe337ac3a60fabf2e3cf92d6c60c7b$/m);

    assert.match(workflow, /^          set -o pipefail\n          sudo -E env "PATH=\$PATH" PLUGINS_ROOT=plugins KB_SRC="\$PWD\/kanboard" harness\/testing\/run-plugin-tests\.sh ModMenu --filter Ownership 2>&1 \| tee ownership\.log$/m);
    assert.match(workflow, /^          if grep -Eq 'Skipped\|No tests executed' ownership\.log; then\n(?:            echo .*\n)?            exit 1\n          fi$/m);
});
