<?php
require_once('../../private/initialize.php');
require_login();
require_once(PRIVATE_PATH . '/classes/CuratedCollections.php');
require_once(PRIVATE_PATH . '/collection_plan.php');
require_once(SHARED_PATH . '/collection_view.php');

$collectionsApi = new CuratedCollections($db, (int) $_SESSION['user_id']);
$dimensions = collection_plan_dimensions();
$targetModes = collection_plan_target_modes();

$view = collection_plan_view($_GET, $_SESSION['collection_view']['kept'] ?? [
    'by' => 'players',
    'then' => 'none',
    'tags' => '',
    'order' => 'asc',
    'play_since' => '',
    'include_to_get_rid_of' => false,
    'target_mode' => 'none',
    'min_per_count' => 0,
    'slot_budget' => 0,
    'max_count' => 12,
]);
$_SESSION['collection_view']['kept'] = $view;
$byTag = $view['by'] === 'tag' || $view['then'] === 'tag';

$collection = $collectionsApi->keptCollection($view['include_to_get_rid_of']);
$playSummary = $collectionsApi->playSummary($view['play_since']);
$plan = collection_plan($collection, $collectionsApi->keptGames($view['include_to_get_rid_of']), $playSummary, $view);

$page_title = 'My Kept Collection';
include(SHARED_PATH . '/header.php');
?>
<link rel="stylesheet" href="<?php echo url_for('/collections/collections.css?v=1'); ?>">
<main class="collection-page" data-collection-key="kept">
    <header class="page-header">
        <p class="section-label"><a href="<?php echo url_for('/collections/index.php'); ?>">Collections</a></p>
        <h1>My Kept Collection</h1>
        <p class="page-lede">Live view of your kept game items compared against your recorded multiplayer plays.</p>
    </header>

    <form class="collection-controls" method="get" action="<?php echo url_for('/collections/kept.php'); ?>">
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
        <label>Benchmark target
            <select name="target_mode">
                <?php foreach ($targetModes as $key => $label) { ?>
                    <option value="<?php echo h($key); ?>" <?php echo $view['target_mode'] === $key ? 'selected' : ''; ?>><?php echo h($label); ?></option>
                <?php } ?>
            </select>
        </label>
        <label>Min / count
            <input type="number" name="min_per_count" min="0" max="20" inputmode="numeric" value="<?php echo h((string) $view['min_per_count']); ?>">
        </label>
        <label>Slot budget
            <input type="number" name="slot_budget" min="0" max="500" inputmode="numeric" value="<?php echo h((string) $view['slot_budget']); ?>">
        </label>
        <label>Max count
            <input type="number" name="max_count" min="2" max="20" inputmode="numeric" value="<?php echo h((string) $view['max_count']); ?>">
        </label>
        <label class="collection-inline-check">
            <input type="checkbox" name="include_to_get_rid_of" value="1" <?php echo $view['include_to_get_rid_of'] ? 'checked' : ''; ?>>
            Include flagged to get rid of
        </label>
        <button type="submit">Update</button>
    </form>

    <?php collection_render_metrics($plan['pareto'], $view['play_since']); ?>
    <?php collection_render_balance_table($plan); ?>

    <section class="collection-section" aria-label="Save snapshot">
        <form class="collection-snapshot-form" method="post" action="<?php echo url_for('/collections/index.php'); ?>">
            <?php echo csrf_input(); ?>
            <input type="hidden" name="action" value="snapshot_kept">
            <?php if ($view['include_to_get_rid_of']) { ?><input type="hidden" name="include_to_get_rid_of" value="1"><?php } ?>
            <label>Save current kept games as a collection
                <input type="text" name="snapshot_name" maxlength="255" required placeholder="Kept snapshot <?php echo h(app_today()); ?>">
            </label>
            <button type="submit">Save snapshot</button>
        </form>
    </section>

    <details class="collection-section" data-fold="items" open>
        <summary><h2>Kept games <small class="menu-support"><?php echo count($collection['items']); ?></small></h2></summary>
        <?php collection_render_groups($plan['groups'], null, $byTag); ?>
    </details>

    <details class="collection-text" data-fold="plain-text">
        <summary>Plain-text list</summary>
        <textarea id="collection-text" rows="12" readonly><?php echo h($plan['text']); ?></textarea>
        <button type="button" class="collection-copy" data-copy="collection-text">Copy list</button>
        <span class="menu-support" aria-live="polite"></span>
    </details>
</main>
<script type="module" src="<?php echo url_for('/collections/collections.js?v=1'); ?>"></script>
<?php include(SHARED_PATH . '/footer.php'); ?>
