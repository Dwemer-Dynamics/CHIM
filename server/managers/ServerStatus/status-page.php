<?php

/**
 * Renders the server status page shown at the application root when something needs attention.
 *
 * Expects $checks (from ServerStatus::run()), $uiUrl and $rootUrl. It is plain
 * PHP so it still renders when the Composer packages, and with them Twig, are
 * missing. A check that one API call can fix gets a button that sends that
 * POST and reloads the page.
 *
 * @var list<array{group: string, name: string, status: string, detail: string, fix: string, action: array{label: string, url: string}|null}> $checks
 * @var string $uiUrl
 * @var string $rootUrl
 */
declare(strict_types=1);

use Chim\Managers\ServerStatus\ServerStatus;

$escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$allPassed = ServerStatus::allPassed($checks);
$groups = [];
foreach ($checks as $check) {
    $groups[$check['group']][] = $check;
}
$labels = [ServerStatus::OK => 'OK', ServerStatus::PENDING => 'Pending', ServerStatus::NOTICE => 'Notice', ServerStatus::ERROR => 'Error'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CHIM: server status</title>
    <style>
        :root { color-scheme: light dark; --ok: #1f8a4c; --pending: #b7791f; --error: #c53030; --line: #8884; }
        body { font-family: system-ui, sans-serif; max-width: 860px; margin: 2rem auto; padding: 0 1rem; line-height: 1.45; }
        h1 { margin-bottom: .25rem; }
        h2 { font-size: 1.05rem; margin: 1.75rem 0 .5rem; }
        table { width: 100%; border-collapse: collapse; }
        td { padding: .45rem .5rem; border-top: 1px solid var(--line); vertical-align: top; }
        td.name { width: 30%; font-weight: 600; }
        td.state { width: 5.5rem; font-weight: 700; }
        .ok { color: var(--ok); } .pending, .notice { color: var(--pending); } .error { color: var(--error); }
        .fix { display: block; margin-top: .2rem; font-family: ui-monospace, monospace; font-size: .85rem; opacity: .85; }
        button.fix-action { margin-top: .4rem; padding: .3rem .8rem; font: inherit; font-size: .9rem; cursor: pointer; }
        .action-error { display: block; margin-top: .3rem; color: var(--error); font-size: .85rem; }
        .summary { padding: .75rem 1rem; border-left: 4px solid currentColor; background: #8881; }
    </style>
</head>
<body>
    <h1>CHIM</h1>
    <?php if ($allPassed): ?>
        <p class="summary ok">Everything is up to date. <a href="<?= $escape($uiUrl) ?>">Open the UI</a>.</p>
    <?php else: ?>
        <p class="summary pending">The server needs attention before it is ready. Fix the items below and reload this page.
            You can still <a href="<?= $escape($uiUrl) ?>">open the UI</a>.</p>
    <?php endif; ?>

    <?php foreach ($groups as $group => $groupChecks): ?>
        <h2><?= $escape($group) ?></h2>
        <table>
            <?php foreach ($groupChecks as $check): ?>
                <tr>
                    <td class="name"><?= $escape($check['name']) ?></td>
                    <td class="state <?= $escape($check['status']) ?>"><?= $escape($labels[$check['status']] ?? $check['status']) ?></td>
                    <td>
                        <?= $escape($check['detail']) ?>
                        <?php if ($check['fix'] !== ''): ?>
                            <span class="fix"><?= $escape($check['fix']) ?></span>
                        <?php endif; ?>
                        <?php if ($check['action'] !== null): ?>
                            <button type="button" class="fix-action" data-url="<?= $escape($check['action']['url']) ?>">
                                <?= $escape($check['action']['label']) ?>
                            </button>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endforeach; ?>
    <script>
        // Sends the fix to the API, then reloads so the page shows the new state.
        const rootUrl = <?= json_encode($rootUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;
        document.querySelectorAll('button.fix-action').forEach((button) => {
            button.addEventListener('click', async () => {
                const cell = button.parentElement;
                cell.querySelector('.action-error')?.remove();
                document.querySelectorAll('button.fix-action').forEach((other) => { other.disabled = true; });
                button.textContent = 'Working…';
                try {
                    const response = await fetch(rootUrl + button.dataset.url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Chim-Request': button.dataset.url.startsWith('api/v1/plugins/') ? 'plugins' : 'migrate' } });
                    if (!response.ok) {
                        const body = await response.json().catch(() => ({}));
                        throw new Error(body.error || ('The server answered ' + response.status + '.'));
                    }
                    window.location.reload();
                } catch (error) {
                    const message = document.createElement('span');
                    message.className = 'action-error';
                    message.textContent = error.message;
                    cell.appendChild(message);
                    button.textContent = 'Try again';
                    document.querySelectorAll('button.fix-action').forEach((other) => { other.disabled = false; });
                }
            });
        });
    </script>
</body>
</html>
