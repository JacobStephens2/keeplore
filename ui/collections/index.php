<?php
require_once('../../private/initialize.php');
require_login();
require_once(PRIVATE_PATH . '/classes/CuratedCollections.php');
require_once(PRIVATE_PATH . '/collection_plan.php');

$collectionsApi = new CuratedCollections($db, (int) $_SESSION['user_id']);
$targetModes = collection_plan_target_modes();
$values = [
    'name' => '',
    'notes' => '',
    'target_mode' => 'none',
    'min_per_count' => '',
    'slot_budget' => '',
    'max_count' => '12',
    'play_since' => '',
];

if (is_post_request()) {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : 'create';
    try {
        if ($action === 'copy_event') {
            $eventId = filter_var($_POST['event_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$eventId) {
                throw new InvalidArgumentException('Choose an event to copy.');
            }
            $customName = is_string($_POST['event_collection_name'] ?? null) ? $_POST['event_collection_name'] : '';
            $id = $collectionsApi->copyFromEvent($eventId, $customName);
            $_SESSION['message'] = 'Collection copied from event.';
            redirect_to(url_for('/collections/show.php?id=' . $id));
        } elseif ($action === 'snapshot_kept') {
            $name = is_string($_POST['snapshot_name'] ?? null) ? $_POST['snapshot_name'] : '';
            $includeRid = ($_POST['include_to_get_rid_of'] ?? '') === '1';
            $id = $collectionsApi->snapshotKept($name, $includeRid);
            $_SESSION['message'] = 'Snapshot saved as a new collection.';
            redirect_to(url_for('/collections/show.php?id=' . $id));
        } else {
            $id = $collectionsApi->save($_POST);
            $_SESSION['message'] = 'Collection created. Add games or copy them from an event.';
            redirect_to(url_for('/collections/show.php?id=' . $id));
        }
    } catch (OutOfBoundsException $error) {
        error_404();
    } catch (InvalidArgumentException $error) {
        $errors[] = $error->getMessage();
        http_response_code(422);
        foreach (array_keys($values) as $field) {
            $values[$field] = is_string($_POST[$field] ?? null) ? $_POST[$field] : '';
        }
    }
}

$savedCollections = $collectionsApi->all();
$keptCount = count($collectionsApi->keptGames(false));
$eventsToCopy = $collectionsApi->eventsToCopy();
$page_title = 'Collections';
include(SHARED_PATH . '/header.php');
?>
<link rel="stylesheet" href="<?php echo url_for('/collections/collections.css?v=6'); ?>">
<main class="collection-page" data-collection-key="index">
    <header class="page-header">
        <h1>Collections</h1>
        <p class="page-lede">View your existing kept games against how often you actually play each player count, or curate target collections for culling and acquisition planning.</p>
    </header>
    <?php echo display_errors($errors); ?>

    <section class="collection-hero" aria-label="My Kept Collection">
        <div>
            <h2>My Kept Collection</h2>
            <p class="menu-support">Live view of your <strong><?php echo $keptCount; ?></strong> kept <?php echo $keptCount === 1 ? 'game' : 'games'; ?> (excluding items flagged to get rid of) compared against your multiplayer play history.</p>
        </div>
        <a class="collection-hero-cta" href="<?php echo url_for('/collections/kept.php'); ?>">View My Kept Collection &rarr;</a>
    </section>

    <section aria-label="Saved collections">
        <h2>Saved collections</h2>
        <?php if ($savedCollections) { ?>
            <ul class="collection-list">
                <?php foreach ($savedCollections as $col) { ?>
                    <li>
                        <a href="<?php echo url_for('/collections/show.php?id=' . $col['id']); ?>"><?php echo h($col['name']); ?></a>
                        <span class="menu-support">
                            <?php echo $col['item_count']; ?> <?php echo $col['item_count'] === 1 ? 'game' : 'games'; ?>
                            (<?php echo $col['kept_count']; ?> kept<?php if ($col['to_acquire_count'] > 0) { ?>, <?php echo $col['to_acquire_count']; ?> to acquire<?php } ?>)<?php if (!empty($col['occasion_count'])) { ?> &middot; <?php echo $col['occasion_count']; ?> <?php echo $col['occasion_count'] === 1 ? 'occasion-buy' : 'occasion-buys'; ?><?php } ?>
                            <?php if ($col['target_mode'] !== 'none') { ?>
                                <span class="collection-badge"><?php echo h($targetModes[$col['target_mode']] ?? $col['target_mode']); ?></span>
                            <?php } ?>
                        </span>
                    </li>
                <?php } ?>
            </ul>
        <?php } else { ?>
            <p class="menu-support">No saved collections yet. Create one below or copy an existing Event.</p>
        <?php } ?>
    </section>

    <div class="collection-forms-grid">
        <form class="collection-form" method="post" action="<?php echo url_for('/collections/index.php'); ?>">
            <?php echo csrf_input(); ?>
            <input type="hidden" name="action" value="create">
            <h2>New collection</h2>
            <label for="name">Name</label>
            <input type="text" id="name" name="name" maxlength="255" required placeholder="Apartment Shelf" value="<?php echo h($values['name']); ?>">
            <label for="target_mode">Sweet-spot target rule</label>
            <select id="target_mode" name="target_mode">
                <?php foreach ($targetModes as $key => $label) { ?>
                    <option value="<?php echo h($key); ?>" <?php echo $values['target_mode'] === $key ? 'selected' : ''; ?>><?php echo h($label); ?></option>
                <?php } ?>
            </select>
            <div class="collection-form-row">
                <label>Min per count
                    <input type="number" name="min_per_count" min="0" max="20" inputmode="numeric" placeholder="e.g. 3" value="<?php echo h($values['min_per_count']); ?>">
                </label>
                <label>Slot budget
                    <input type="number" name="slot_budget" min="0" max="500" inputmode="numeric" placeholder="e.g. 45" value="<?php echo h($values['slot_budget']); ?>">
                </label>
                <label>Max count
                    <input type="number" name="max_count" min="2" max="20" inputmode="numeric" value="<?php echo h($values['max_count']); ?>">
                </label>
            </div>
            <label for="play_since">Count plays since <span class="menu-support">(optional, blank = all history)</span></label>
            <input type="date" id="play_since" name="play_since" value="<?php echo h($values['play_since']); ?>">
            <label for="notes">Notes <span class="menu-support">(optional)</span></label>
            <textarea id="notes" name="notes" rows="3" placeholder="Purpose, shelf limit, or curation rules"><?php echo h($values['notes']); ?></textarea>
            <div class="collection-actions">
                <button type="submit">Create collection</button>
            </div>
        </form>

        <form class="collection-form" method="post" action="<?php echo url_for('/collections/index.php'); ?>">
            <?php echo csrf_input(); ?>
            <input type="hidden" name="action" value="copy_event">
            <h2>Copy from an Event</h2>
            <p class="menu-support">Import an existing Event's name, notes, planned games, and per-item notes into a new Collection. The Event itself stays untouched.</p>
            <?php if ($eventsToCopy) { ?>
                <label for="event_id">Event</label>
                <select id="event_id" name="event_id" required>
                    <?php foreach ($eventsToCopy as $event) { ?>
                        <option value="<?php echo $event['id']; ?>">
                            <?php echo h($event['name']); ?> (<?php echo $event['item_count']; ?> <?php echo $event['item_count'] === 1 ? 'game' : 'games'; ?>)
                        </option>
                    <?php } ?>
                </select>
                <label for="event_collection_name">Collection name <span class="menu-support">(optional — defaults to the event name)</span></label>
                <input type="text" id="event_collection_name" name="event_collection_name" maxlength="255" placeholder="Keep event name">
                <div class="collection-actions">
                    <button type="submit">Copy to collection</button>
                </div>
            <?php } else { ?>
                <p class="menu-support">No events exist yet.</p>
            <?php } ?>
        </form>
    </div>
</main>
<?php include(SHARED_PATH . '/footer.php'); ?>
