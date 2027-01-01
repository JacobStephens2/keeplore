<?php
require_once('../../private/initialize.php');
require_login();
require_once(PRIVATE_PATH . '/classes/CuratedCollections.php');
require_once(PRIVATE_PATH . '/collection_plan.php');
require_once(SHARED_PATH . '/collection_view.php');

$collectionsApi = new CuratedCollections($db, (int) $_SESSION['user_id']);
$id = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$collection = $id ? $collectionsApi->find($id) : null;
if ($collection === null) {
    error_404();
}

$dimensions = collection_plan_dimensions();
$view = collection_plan_view($_GET, array_merge($_SESSION['collection_view'][$id] ?? [], $collection));
$_SESSION['collection_view'][$id] = [
    'by' => $view['by'],
    'then' => $view['then'],
    'tags' => $view['tags'],
    'order' => $view['order'],
    'play_since' => $view['play_since'],
];
$byTag = $view['by'] === 'tag' || $view['then'] === 'tag';

$keptGames = $collectionsApi->keptGames(false);
$playSummary = $collectionsApi->playSummary($view['play_since']);
$plan = collection_plan($collection, $keptGames, $playSummary, $view);
$toAdd = $collectionsApi->itemsToAdd($id);
$toAcquire = $plan['to_acquire'];
$cullCandidates = $plan['cull_candidates'];

$page_title = $collection['name'];
include(SHARED_PATH . '/header.php');
?>
<link rel="stylesheet" href="<?php echo url_for('/collections/collections.css?v=1'); ?>">
<main class="collection-page" data-collection-key="show-<?php echo $id; ?>">
    <header class="page-header">
        <p class="section-label"><a href="<?php echo url_for('/collections/index.php'); ?>">Collections</a></p>
        <h1><?php echo h($collection['name']); ?></h1>
        <p class="page-lede"><?php echo h($plan['target_label']); ?></p>
        <?php if ($collection['notes'] !== '') { ?><p class="collection-notes"><?php echo h($collection['notes']); ?></p><?php } ?>
        <p><a href="<?php echo url_for('/collections/edit.php?id=' . $id); ?>">Edit collection</a></p>
    </header>

    <?php collection_render_metrics($plan['pareto'], $view['play_since']); ?>
    <?php collection_render_balance_table($plan); ?>

    <?php if ($toAcquire['items']) { ?>
        <details class="collection-text" id="collection-acquire" data-fold="acquire" open>
            <summary>To acquire <small class="menu-support"><?php echo count($toAcquire['items']); ?> not kept</small></summary>
            <p class="menu-support">Items in this collection you do not currently keep.</p>
            <ul>
                <?php foreach ($toAcquire['items'] as $item) { ?>
                    <li>
                        <a href="<?php echo url_for('/artifacts/edit.php?id=' . $item['id']); ?>" target="_blank" rel="noopener"><?php echo h($item['Title']); ?></a>
                        <?php $best = item_best_counts_label($item); echo $best !== '' ? ' (best ' . h($best) . ')' : ''; ?>
                        <?php if ($item['note'] !== '') { ?><small class="menu-support"><?php echo h($item['note']); ?></small><?php } ?>
                    </li>
                <?php } ?>
            </ul>
            <textarea id="collection-acquire-text" rows="<?php echo min(10, count($toAcquire['items']) + 1); ?>" readonly><?php echo h($toAcquire['text']); ?></textarea>
            <button type="button" class="collection-copy" data-copy="collection-acquire-text">Copy acquisition list</button>
            <span class="menu-support" aria-live="polite"></span>
        </details>
    <?php } ?>

    <details class="collection-add" data-fold="add-games" <?php echo $collection['items'] ? '' : 'open data-fold-keep-open'; ?>>
        <summary>Add games from Keeplore</summary>
        <p class="menu-support">Both kept and not-kept items appear here so acquisition proposals can live alongside owned games.</p>
        <?php if ($toAdd) { ?>
            <form class="collection-add-form" method="post" action="<?php echo url_for('/collections/item.php'); ?>">
                <?php echo csrf_input(); ?>
                <input type="hidden" name="collection_id" value="<?php echo $id; ?>">
                <input type="hidden" name="action" value="add">
                <label for="collection-add-filter">Find games</label>
                <input type="search" id="collection-add-filter" class="collection-add-filter" placeholder="Search your items" autocomplete="off" aria-controls="collection-add-list">
                <label class="collection-choice"><input type="checkbox" class="collection-add-games-only" checked> Games only</label>
                <div class="collection-add-list" id="collection-add-list">
                    <?php foreach ($toAdd as $candidate) { ?>
                        <label class="collection-choice" data-game="<?php echo $candidate['is_game'] ? '1' : '0'; ?>" data-title="<?php echo h(mb_strtolower($candidate['Title'])); ?>">
                            <input type="checkbox" name="item_ids[]" value="<?php echo $candidate['id']; ?>">
                            <span><?php echo h($candidate['Title']); ?>
                                <?php if (!$candidate['is_kept']) { ?><span class="collection-badge">Not kept</span><?php } ?>
                                <?php if ($candidate['facts'] !== '') { ?><small class="menu-support"><?php echo h($candidate['facts']); ?></small><?php } ?>
                            </span>
                        </label>
                    <?php } ?>
                </div>
                <p class="collection-add-empty menu-support" hidden>No games match.</p>
                <button type="submit" class="collection-add-submit">Add selected games</button>
            </form>
        <?php } else { ?>
            <p class="menu-support">Every item in Keeplore is already in this collection.</p>
        <?php } ?>
    </details>

    <?php if ($collection['items']) { ?>
        <details class="collection-section" data-fold="items" open>
            <summary><h2>Games in collection <small class="menu-support"><?php echo count($collection['items']); ?></small></h2></summary>
            <form class="collection-controls" method="get" action="<?php echo url_for('/collections/show.php'); ?>">
                <input type="hidden" name="id" value="<?php echo $id; ?>">
                <label>Group by
                    <select name="by">
                        <?php foreach ($dimensions as $key => $label) { ?>
                            <option value="<?php echo h($key); ?>" <?php echo $view['by'] === $key ? 'selected' : ''; ?>><?php echo h($label); ?></option>
                        <?php } ?>
                    </select>
                </label>
                <label>Then by
                    <select name="then">
                        <?php foreach ($dimensions as $key => $label) { ?>
                            <option value="<?php echo h($key); ?>" <?php echo $view['then'] === $key ? 'selected' : ''; ?>><?php echo h($label); ?></option>
                        <?php } ?>
                    </select>
                </label>
                <label>Sweet spot order
                    <select name="order">
                        <option value="asc" <?php echo $view['order'] === 'asc' ? 'selected' : ''; ?>>Ascending</option>
                        <option value="desc" <?php echo $view['order'] === 'desc' ? 'selected' : ''; ?>>Descending</option>
                    </select>
                </label>
                <label>Only these tags
                    <input type="text" name="tags" placeholder="casual, main" value="<?php echo h($view['tags']); ?>">
                </label>
                <label>Plays since
                    <input type="date" name="play_since" value="<?php echo h($view['play_since']); ?>">
                </label>
                <button type="submit">Update</button>
            </form>
            <?php collection_render_groups($plan['groups'], $id, $byTag); ?>
        </details>

        <details class="collection-text" data-fold="plain-text">
            <summary>Plain-text list</summary>
            <textarea id="collection-text" rows="12" readonly><?php echo h($plan['text']); ?></textarea>
            <button type="button" class="collection-copy" data-copy="collection-text">Copy list</button>
            <span class="menu-support" aria-live="polite"></span>
        </details>
    <?php } ?>

    <details class="collection-section" data-fold="cull-candidates">
        <summary><h2>Kept, not in this collection <small class="menu-support"><?php echo count($cullCandidates); ?> cull candidates</small></h2></summary>
        <p class="menu-support">Your kept games (excluding items already flagged to get rid of) outside this collection, sorted by plays in the selected window.</p>
        <?php if ($cullCandidates) { ?>
            <div class="collection-balance-wrap">
                <table class="collection-diff-table">
                    <thead>
                        <tr>
                            <th>Game</th>
                            <th>Sweet spot</th>
                            <th class="num">Plays</th>
                            <th>Last use</th>
                            <th>Tags</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($cullCandidates as $game) { ?>
                            <tr>
                                <td>
                                    <a href="<?php echo url_for('/artifacts/edit.php?id=' . $game['id']); ?>" target="_blank" rel="noopener"><?php echo h($game['Title']); ?></a>
                                    <?php if (!empty($game['is_in_secondary_collection'])) { ?><span class="collection-badge collection-badge-dashed">Secondary</span><?php } ?>
                                </td>
                                <td><?php $best = item_best_counts_label($game); echo $best !== '' ? h($best) : '&mdash;'; ?></td>
                                <td class="num"><?php echo $game['plays_in_window']; ?></td>
                                <td><?php echo $game['last_use'] ? h($game['last_use']) : '&mdash;'; ?></td>
                                <td><?php echo $game['tags'] ? h(implode(', ', $game['tags'])) : '&mdash;'; ?></td>
                            </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
        <?php } else { ?>
            <p class="menu-support">Every kept game is already in this collection.</p>
        <?php } ?>
    </details>

    <?php if ($collection['items']) { ?>
        <details class="collection-section collection-manage" data-fold="notes">
            <summary><h2>Item notes</h2></summary>
            <p class="menu-support">A short rationale per game (for example, &ldquo;2p main &middot; 13 plays&rdquo; or &ldquo;acquisition proposal&rdquo;).</p>
            <?php foreach ($collection['items'] as $item) { ?>
                <form class="collection-item-row" method="post" action="<?php echo url_for('/collections/item.php'); ?>">
                    <?php echo csrf_input(); ?>
                    <input type="hidden" name="collection_id" value="<?php echo $id; ?>">
                    <input type="hidden" name="item_id" value="<?php echo $item['id']; ?>">
                    <a class="collection-item-title" href="<?php echo url_for('/artifacts/edit.php?id=' . $item['id']); ?>" target="_blank" rel="noopener"><?php echo h($item['Title']); ?></a>
                    <label><span class="sr-only">Note for <?php echo h($item['Title']); ?></span>
                        <input type="text" name="note" maxlength="255" placeholder="Note" value="<?php echo h($item['note']); ?>">
                    </label>
                    <button type="submit" name="action" value="update">Save</button>
                    <button type="submit" name="action" value="remove" class="collection-remove" aria-label="Remove <?php echo h($item['Title']); ?> from this collection">Remove</button>
                </form>
            <?php } ?>
        </details>
    <?php } ?>
</main>
<script type="module" src="<?php echo url_for('/collections/collections.js?v=1'); ?>"></script>
<?php include(SHARED_PATH . '/footer.php'); ?>
