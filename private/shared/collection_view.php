<?php
/**
 * Shared rendering helpers for ui/collections/show.php and ui/collections/kept.php:
 * Pareto metrics bar, Sweet-Spot Balance table, and grouped items checklist.
 */
function collection_render_metrics(array $pareto, string $playSince): void
{
    $windowLabel = $playSince !== '' ? 'Since ' . $playSince : 'All recorded uses';
    ?>
    <section class="collection-metrics" aria-label="Collection summary">
        <div class="collection-metric">
            <span class="collection-metric-label">Total games</span>
            <strong><?php echo number_format($pareto['total_boxes']); ?></strong>
            <small><?php echo number_format($pareto['kept_boxes']); ?> kept<?php if ($pareto['to_acquire_boxes'] > 0) { ?>, <?php echo number_format($pareto['to_acquire_boxes']); ?> to acquire<?php } ?><?php if (!empty($pareto['occasion_boxes'])) { ?> &middot; <?php echo number_format($pareto['occasion_boxes']); ?> <?php echo $pareto['occasion_boxes'] === 1 ? 'occasion-buy' : 'occasion-buys'; ?><?php } ?></small>
        </div>
        <div class="collection-metric">
            <span class="collection-metric-label">Secondary overflow</span>
            <strong><?php echo number_format($pareto['secondary_boxes']); ?></strong>
            <small>of <?php echo number_format($pareto['total_boxes']); ?> games</small>
        </div>
        <div class="collection-metric">
            <span class="collection-metric-label">Sweet-spot slots</span>
            <strong><?php echo number_format($pareto['total_slots']); ?></strong>
            <small><?php echo $pareto['short_counts'] > 0 ? number_format($pareto['short_counts']) . ' short' : 'No short counts'; ?></small>
        </div>
        <div class="collection-metric">
            <span class="collection-metric-label">Play coverage</span>
            <strong><?php echo number_format($pareto['play_coverage_pct'], 1); ?>%</strong>
            <small><?php echo number_format($pareto['plays_covered']); ?> / <?php echo number_format($pareto['total_kept_plays']); ?> plays &middot; <?php echo h($windowLabel); ?></small>
        </div>
        <div class="collection-metric">
            <span class="collection-metric-label">Plays per kept box</span>
            <strong><?php echo number_format($pareto['plays_per_kept_box'], 2); ?></strong>
            <small><?php echo h($windowLabel); ?></small>
        </div>
        <?php if (!empty($pareto['has_shelves'])) { ?>
            <div class="collection-metric">
                <span class="collection-metric-label">Front shelf</span>
                <strong><?php echo number_format($pareto['front_boxes']); ?></strong>
                <small><?php echo number_format($pareto['bench_boxes']); ?> bench &middot; <?php echo number_format($pareto['exception_boxes']); ?> exception</small>
            </div>
        <?php } ?>
    </section>
    <?php
}

function collection_render_balance_table(array $plan, ?int $collectionId = null): void
{
    $coverage = $plan['coverage'];
    $hasTargets = !empty($plan['has_targets']) || $plan['view']['target_mode'] !== 'none';
    $hasShelves = !empty($plan['pareto']['has_shelves']);
    $customTargets = (array) ($plan['view']['custom_targets'] ?? []);
    $maxPlayShare = max(1.0, ...array_column($coverage, 'play_share'));
    ?>
    <section class="collection-section" aria-label="Sweet-spot balance">
        <h2>Sweet-spot balance</h2>
        <p class="menu-support">
            <strong><?php echo h($plan['target_label']); ?></strong>.
            Targets are minimum floors, never maximum caps. <code>Casual</code> / <code>Main</code> / <code>Other</code> reflect item tags at each individual player count. Play shares count multiplayer uses (&ge;2 recorded participants: <?php echo number_format($plan['play_shares']['total']); ?> total).
        </p>
        <div class="collection-balance-wrap">
            <table class="collection-balance">
                <thead>
                    <tr>
                        <th>Count</th>
                        <th class="num">Total</th>
                        <?php if ($hasShelves) { ?><th class="num">Front</th><?php } ?>
                        <th class="num">Casual</th>
                        <th class="num">Main</th>
                        <th class="num">Other</th>
                        <?php if ($hasTargets) { ?><th class="num">Target</th><th>Status</th><?php } ?>
                        <th class="num">Slot %</th>
                        <th class="num">Your plays</th>
                        <th class="collection-bar-cell">Play share</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($coverage as $row) { ?>
                        <tr>
                            <td><?php echo h($row['label']); ?></td>
                            <td class="num"><?php echo $row['actual']; ?></td>
                            <?php if ($hasShelves) { ?><td class="num"><?php echo $row['front']; ?></td><?php } ?>
                            <td class="num"><?php echo $row['casual']; ?></td>
                            <td class="num"><?php echo $row['main']; ?></td>
                            <td class="num"><?php echo $row['other']; ?></td>
                            <?php if ($hasTargets) { ?>
                                <td class="num"><?php echo $row['target'] !== null ? $row['target'] : '&mdash;'; ?><?php if (!empty($row['is_custom_target'])) { ?><span class="collection-target-mark" title="Custom target">*</span><?php } ?></td>
                                <td class="collection-status-<?php echo h($row['status']); ?>">
                                    <?php
                                    if ($row['status'] === 'short') {
                                        echo 'Short (' . ($row['target'] - $row['actual']) . ')';
                                    } elseif ($row['status'] === 'met') {
                                        echo 'Met';
                                    } elseif ($row['status'] === 'above') {
                                        echo '+' . ($row['actual'] - $row['target']);
                                    } else {
                                        echo '&mdash;';
                                    }
                                    ?>
                                </td>
                            <?php } ?>
                            <td class="num"><?php echo number_format($row['slot_share'], 1); ?>%</td>
                            <td class="num"><?php echo $row['play_count']; ?> (<?php echo number_format($row['play_share'], 1); ?>%)</td>
                            <td class="collection-bar-cell">
                                <?php $barWidth = $maxPlayShare > 0 ? round(100 * $row['play_share'] / $maxPlayShare, 1) : 0; ?>
                                <div class="collection-bar" style="width:<?php echo $barWidth; ?>%"></div>
                            </td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
        <?php if ($collectionId !== null) { ?>
            <details class="collection-targets-editor" data-fold="custom-targets">
                <summary>Customize targets per count<?php if ($customTargets) { ?> <small class="menu-support"><?php echo count($customTargets); ?> custom</small><?php } ?></summary>
                <p class="menu-support">Leave blank to use the formula target (shown as placeholder), enter <code>0</code> to clear a count&rsquo;s target, or enter any whole number <code>1&ndash;99</code>.</p>
                <form class="collection-keep-scroll" method="post" action="<?php echo url_for('/collections/item.php'); ?>">
                    <?php echo csrf_input(); ?>
                    <input type="hidden" name="collection_id" value="<?php echo $collectionId; ?>">
                    <div class="collection-targets-grid">
                        <?php foreach ($coverage as $row) {
                            $n = $row['players'];
                            $val = array_key_exists($n, $customTargets) ? (string) $customTargets[$n] : '';
                            $placeholder = $row['formula_target'] !== null ? (string) $row['formula_target'] : '—';
                            ?>
                            <label>
                                <span><?php echo $n; ?>p</span>
                                <input type="number" name="custom_targets[<?php echo $n; ?>]" min="0" max="99" inputmode="numeric" placeholder="<?php echo h($placeholder); ?>" value="<?php echo h($val); ?>">
                            </label>
                        <?php } ?>
                    </div>
                    <div class="collection-actions">
                        <button type="submit" name="action" value="save_targets">Save custom targets</button>
                        <?php if ($customTargets) { ?>
                            <button type="submit" name="action" value="clear_targets" class="collection-remove">Clear all overrides</button>
                        <?php } ?>
                    </div>
                </form>
            </details>
        <?php } ?>
    </section>
    <?php
}

function collection_render_groups(array $groups, ?int $collectionId, bool $byTag, bool $byShelf = false): void
{
    static $tableSeq = 0;
    static $statusRendered = false;
    $shelves = collection_plan_shelves();
    $shelfOrder = ['front' => 0, 'bench' => 1, 'exception' => 2, '' => 3];
    $showTags = !$byTag;
    $showShelf = $collectionId !== null && !$byShelf;
    $showAction = $collectionId !== null;
    if (!$statusRendered) {
        $statusRendered = true;
        echo '<p class="sr-only" role="status" id="collection-sort-status"></p>';
    }
    foreach ($groups as $group) {
        ?>
        <div class="collection-group">
            <?php if ($group['label'] !== '') { ?>
                <h3><?php echo h($group['label']); ?> <small class="menu-support"><?php echo count($group['items']); ?></small></h3>
            <?php } ?>
            <?php $subs = $group['groups'] ?: [['label' => '', 'items' => $group['items']]]; ?>
            <?php foreach ($subs as $sub) {
                $tableSeq++;
                $tableId = 'collection-group-table-' . $tableSeq;
                $captionId = 'collection-group-caption-' . $tableSeq;
                $captionText = trim(($group['label'] !== '' ? $group['label'] : 'Collection games') . ($sub['label'] !== '' ? ' — ' . $sub['label'] : ''));
                ?>
                <?php if ($sub['label'] !== '') { ?><h4><?php echo h($sub['label']); ?></h4><?php } ?>
                <div tabindex="0" role="region" aria-labelledby="<?php echo $captionId; ?>" class="collection-items-table-wrap">
                    <table id="<?php echo $tableId; ?>" class="collection-items-table<?php echo $showTags ? '' : ' no-tags'; ?><?php echo $showShelf ? '' : ' no-shelf'; ?><?php echo $showAction ? '' : ' no-action'; ?>">
                        <caption id="<?php echo $captionId; ?>" class="sr-only"><?php echo h($captionText); ?></caption>
                        <thead>
                            <tr>
                                <th scope="col" class="col-game" data-type="text" aria-sort="ascending">
                                    <button type="button" commandfor="<?php echo $tableId; ?>" command="--sort" aria-description="Sortable">Game<span class="collection-sort-icon" aria-hidden="true"></span></button>
                                </th>
                                <th scope="col" class="col-players" data-type="number">
                                    <button type="button" commandfor="<?php echo $tableId; ?>" command="--sort" aria-description="Sortable">Players<span class="collection-sort-icon" aria-hidden="true"></span></button>
                                </th>
                                <th scope="col" class="col-time" data-type="number">
                                    <button type="button" commandfor="<?php echo $tableId; ?>" command="--sort" aria-description="Sortable">Time<span class="collection-sort-icon" aria-hidden="true"></span></button>
                                </th>
                                <th scope="col" class="col-plays num" data-type="number">
                                    <button type="button" commandfor="<?php echo $tableId; ?>" command="--sort" aria-description="Sortable">Plays<span class="collection-sort-icon" aria-hidden="true"></span></button>
                                </th>
                                <?php if ($showTags) { ?>
                                    <th scope="col" class="col-tags" data-type="text">
                                        <button type="button" commandfor="<?php echo $tableId; ?>" command="--sort" aria-description="Sortable">Tags<span class="collection-sort-icon" aria-hidden="true"></span></button>
                                    </th>
                                <?php } ?>
                                <?php if ($showShelf) { ?>
                                    <th scope="col" class="col-shelf" data-type="number">
                                        <button type="button" commandfor="<?php echo $tableId; ?>" command="--sort" aria-description="Sortable">Shelf<span class="collection-sort-icon" aria-hidden="true"></span></button>
                                    </th>
                                <?php } ?>
                                <?php if ($showAction) { ?>
                                    <th scope="col" class="col-action"><span class="sr-only">Action</span></th>
                                <?php } ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sub['items'] as $item) {
                                $range = item_player_range($item);
                                $best = item_best_counts_label($item);
                                $playersText = $range !== '' ? ($best === '' ? $range : $range . ' (' . $best . ')') : ($best !== '' ? 'best ' . $best : '');
                                $ssCounts = item_sweet_spot_counts($item);
                                $playersSort = $ssCounts !== [] ? (int) $ssCounts[0] : (int) ($item['MnP'] ?? 999);
                                $timeText = item_play_time($item);
                                $timeSort = (int) ($item['MxT'] ?? $item['MnT'] ?? 9999);
                                $plays = (int) ($item['plays_in_window'] ?? 0);
                                $tags = (array) ($item['tags'] ?? []);
                                $tagsSort = $tags !== [] ? mb_strtolower(implode(', ', $tags)) : '~';
                                $shelfKey = (string) ($item['shelf'] ?? '');
                                $shelfSort = $shelfOrder[$shelfKey] ?? 3;
                                ?>
                                <tr>
                                    <th scope="row" data-value="<?php echo h(mb_strtolower((string) $item['Title'])); ?>">
                                        <a class="collection-table-title" href="<?php echo url_for('/artifacts/edit.php?id=' . $item['id']); ?>" target="_blank" rel="noopener"><?php echo h($item['Title']); ?></a>
                                        <?php if (empty($item['is_kept'])) { ?><span class="collection-badge">Not kept</span><?php } ?>
                                        <?php if (!empty($item['to_get_rid_of'])) { ?><span class="collection-badge">To get rid of</span><?php } ?>
                                        <?php if (!$showShelf && !empty($item['is_in_secondary_collection'])) { ?><span class="collection-badge collection-badge-dashed">Secondary</span><?php } ?>
                                        <?php if ($item['note'] !== '') { ?>
                                            <span class="collection-table-note"><?php echo h($item['note']); ?></span>
                                        <?php } ?>
                                    </th>
                                    <td data-label="Players" data-value="<?php echo $playersSort; ?>" class="collection-cell-nowrap num-font"><?php echo $playersText !== '' ? h($playersText) : '&mdash;'; ?></td>
                                    <td data-label="Time" data-value="<?php echo $timeSort; ?>" class="collection-cell-nowrap num-font"><?php echo $timeText !== '' ? h($timeText) : '&mdash;'; ?></td>
                                    <td data-label="Plays" data-value="<?php echo $plays; ?>" class="num num-font"><?php echo $plays; ?></td>
                                    <?php if ($showTags) { ?>
                                        <td data-label="Tags" data-value="<?php echo h($tagsSort); ?>">
                                            <?php if ($tags) { ?>
                                                <div class="collection-cell-badges">
                                                    <?php foreach ($tags as $tag) { ?><span class="collection-tag-chip"><?php echo h($tag); ?></span><?php } ?>
                                                </div>
                                            <?php } else { ?>
                                                <span class="collection-muted">&mdash;</span>
                                            <?php } ?>
                                        </td>
                                    <?php } ?>
                                    <?php if ($showShelf) { ?>
                                        <td data-label="Shelf" data-value="<?php echo $shelfSort; ?>">
                                            <div class="collection-cell-badges">
                                                <?php if ($shelfKey !== '' && isset($shelves[$shelfKey])) { ?>
                                                    <span class="collection-pill collection-pill-<?php echo h($shelfKey); ?>"><?php echo h($shelves[$shelfKey]); ?></span>
                                                <?php } ?>
                                                <?php if (!empty($item['is_in_secondary_collection'])) { ?><span class="collection-pill collection-pill-secondary">Secondary</span><?php } ?>
                                            </div>
                                        </td>
                                    <?php } ?>
                                    <?php if ($showAction) { ?>
                                        <td data-label="Action" class="collection-cell-action">
                                            <form class="collection-line-remove collection-keep-scroll" method="post" action="<?php echo url_for('/collections/item.php'); ?>">
                                                <?php echo csrf_input(); ?>
                                                <input type="hidden" name="collection_id" value="<?php echo $collectionId; ?>">
                                                <input type="hidden" name="item_id" value="<?php echo $item['id']; ?>">
                                                <button type="submit" name="action" value="remove" class="collection-remove-ghost" aria-label="Remove <?php echo h($item['Title']); ?> from this collection">Remove</button>
                                            </form>
                                        </td>
                                    <?php } ?>
                                </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
            <?php } ?>
        </div>
        <?php
    }
}
