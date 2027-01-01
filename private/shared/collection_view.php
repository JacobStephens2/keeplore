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

function collection_render_context_matrix(array $plan): void
{
    $matrix = $plan['context_matrix'] ?? [];
    if ($matrix === []) {
        return;
    }
    $hasShelves = !empty($plan['pareto']['has_shelves']);
    $maxPlayShare = max(1.0, ...array_column($matrix, 'play_share'));
    ?>
    <details class="collection-section" data-fold="context-matrix" open>
        <summary><h2>Play-context matrix (2p&ndash;7p+)</h2></summary>
        <p class="menu-support">
            Collapses individual counts into 5 table bands by role contrast (<code>casual</code> vs <code>main</code> tags) to reduce choice-set complexity when picking a game.
        </p>
        <div class="collection-balance-wrap">
            <table class="collection-balance">
                <thead>
                    <tr>
                        <th>Band</th>
                        <th class="num">Boxes</th>
                        <?php if ($hasShelves) { ?><th class="num">Front</th><?php } ?>
                        <th class="num">Casual</th>
                        <th class="num">Main</th>
                        <th class="num">Other</th>
                        <th class="num">Your plays</th>
                        <th class="collection-bar-cell">Play share</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($matrix as $row) { ?>
                        <tr>
                            <td><?php echo h($row['label']); ?></td>
                            <td class="num"><?php echo $row['total']; ?></td>
                            <?php if ($hasShelves) { ?><td class="num"><?php echo $row['front']; ?></td><?php } ?>
                            <td class="num"><?php echo $row['casual']; ?></td>
                            <td class="num"><?php echo $row['main']; ?></td>
                            <td class="num"><?php echo $row['other']; ?></td>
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
    </details>
    <?php
}

function collection_render_balance_table(array $plan): void
{
    $coverage = $plan['coverage'];
    $hasTargets = $plan['view']['target_mode'] !== 'none';
    $maxPlayShare = max(1.0, ...array_column($coverage, 'play_share'));
    ?>
    <section class="collection-section" aria-label="Sweet-spot balance">
        <h2>Sweet-spot balance</h2>
        <p class="menu-support">
            <strong><?php echo h($plan['target_label']); ?></strong>.
            Targets are minimum floors, never maximum caps. Play shares count multiplayer uses (&ge;2 recorded participants: <?php echo number_format($plan['play_shares']['total']); ?> total).
        </p>
        <div class="collection-balance-wrap">
            <table class="collection-balance">
                <thead>
                    <tr>
                        <th>Count</th>
                        <th class="num">In collection</th>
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
                            <?php if ($hasTargets) { ?>
                                <td class="num"><?php echo $row['target'] ?? '&mdash;'; ?></td>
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
    </section>
    <?php
}

function collection_render_groups(array $groups, ?int $collectionId, bool $byTag, bool $byShelf = false): void
{
    $shelves = collection_plan_shelves();
    foreach ($groups as $group) {
        ?>
        <div class="collection-group">
            <?php if ($group['label'] !== '') { ?>
                <h3><?php echo h($group['label']); ?> <small class="menu-support"><?php echo count($group['items']); ?></small></h3>
            <?php } ?>
            <?php $subs = $group['groups'] ?: [['label' => '', 'items' => $group['items']]]; ?>
            <?php foreach ($subs as $sub) { ?>
                <?php if ($sub['label'] !== '') { ?><h4><?php echo h($sub['label']); ?></h4><?php } ?>
                <ul class="collection-items">
                    <?php foreach ($sub['items'] as $item) { ?>
                        <li>
                            <div class="collection-line">
                                <a href="<?php echo url_for('/artifacts/edit.php?id=' . $item['id']); ?>" target="_blank" rel="noopener"><?php echo h($item['Title']); ?></a><?php
                                $details = [];
                                $range = item_player_range($item);
                                $best = item_best_counts_label($item);
                                if ($range !== '') {
                                    $details[] = $best === '' ? $range : $range . ' (' . $best . ')';
                                } elseif ($best !== '') {
                                    $details[] = 'best ' . $best;
                                }
                                $time = item_play_time($item);
                                if ($time !== '') {
                                    $details[] = $time;
                                }
                                if ($item['plays_in_window'] > 0) {
                                    $details[] = $item['plays_in_window'] . ($item['plays_in_window'] === 1 ? ' play' : ' plays');
                                }
                                if ($item['note'] !== '') {
                                    $details[] = $item['note'];
                                }
                                echo $details ? ', ' . h(implode(', ', $details)) : '';
                                ?>
                                <?php if (!$byShelf && ($item['shelf'] ?? '') !== '' && isset($shelves[$item['shelf']])) { ?><span class="collection-badge collection-badge-shelf"><?php echo h($shelves[$item['shelf']]); ?></span><?php } ?>
                                <?php if (empty($item['is_kept'])) { ?><span class="collection-badge">Not kept</span><?php } ?>
                                <?php if (!empty($item['is_in_secondary_collection'])) { ?><span class="collection-badge collection-badge-dashed">Secondary</span><?php } ?>
                                <?php if (!empty($item['to_get_rid_of'])) { ?><span class="collection-badge">To get rid of</span><?php } ?>
                                <?php if ($collectionId !== null) { ?>
                                    <form class="collection-line-remove collection-keep-scroll" method="post" action="<?php echo url_for('/collections/item.php'); ?>">
                                        <?php echo csrf_input(); ?>
                                        <input type="hidden" name="collection_id" value="<?php echo $collectionId; ?>">
                                        <input type="hidden" name="item_id" value="<?php echo $item['id']; ?>">
                                        <button type="submit" name="action" value="remove" class="collection-remove" aria-label="Remove <?php echo h($item['Title']); ?> from this collection">Remove</button>
                                    </form>
                                <?php } ?>
                            </div>
                            <?php if ($item['tags'] && !$byTag) { ?><small class="menu-support"><?php echo h(implode(', ', $item['tags'])); ?></small><?php } ?>
                        </li>
                    <?php } ?>
                </ul>
            <?php } ?>
        </div>
        <?php
    }
}
