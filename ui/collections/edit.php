<?php
require_once('../../private/initialize.php');
require_login();
require_once(PRIVATE_PATH . '/classes/CuratedCollections.php');
require_once(PRIVATE_PATH . '/collection_plan.php');

$collectionsApi = new CuratedCollections($db, (int) $_SESSION['user_id']);
$id = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$collection = $id ? $collectionsApi->find($id) : null;
if ($collection === null) {
    error_404();
}
$targetModes = collection_plan_target_modes();
$values = $collection;
if (is_post_request()) {
    try {
        $collectionsApi->save($_POST, $id);
        $_SESSION['message'] = 'Collection updated.';
        redirect_to(url_for('/collections/show.php?id=' . $id));
    } catch (InvalidArgumentException $error) {
        $errors[] = $error->getMessage();
        http_response_code(422);
        foreach (['name', 'notes', 'target_mode', 'min_per_count', 'slot_budget', 'max_count', 'play_since'] as $field) {
            $values[$field] = is_string($_POST[$field] ?? null) ? $_POST[$field] : '';
        }
        $values['custom_targets'] = is_array($_POST['custom_targets'] ?? null) ? $_POST['custom_targets'] : [];
    } catch (OutOfBoundsException $error) {
        error_404();
    }
}
$page_title = 'Edit ' . $collection['name'];
include(SHARED_PATH . '/header.php');
?>
<link rel="stylesheet" href="<?php echo url_for('/collections/collections.css?v=4'); ?>">
<main class="collection-page">
    <header class="page-header">
        <p class="section-label"><a href="<?php echo url_for('/collections/show.php?id=' . $id); ?>"><?php echo h($collection['name']); ?></a></p>
        <h1>Edit collection</h1>
    </header>
    <?php echo display_errors($errors); ?>
    <form class="collection-form" method="post" action="<?php echo url_for('/collections/edit.php?id=' . $id); ?>">
        <?php echo csrf_input(); ?>
        <label for="name">Name</label>
        <input type="text" id="name" name="name" maxlength="255" required value="<?php echo h($values['name']); ?>">
        <label for="target_mode">Sweet-spot target rule</label>
        <select id="target_mode" name="target_mode">
            <?php foreach ($targetModes as $key => $label) { ?>
                <option value="<?php echo h($key); ?>" <?php echo $values['target_mode'] === $key ? 'selected' : ''; ?>><?php echo h($label); ?></option>
            <?php } ?>
        </select>
        <div class="collection-form-row">
            <label>Min per count
                <input type="number" name="min_per_count" min="0" max="20" inputmode="numeric" value="<?php echo h((string) $values['min_per_count']); ?>">
            </label>
            <label>Slot budget
                <input type="number" name="slot_budget" min="0" max="500" inputmode="numeric" value="<?php echo h((string) $values['slot_budget']); ?>">
            </label>
            <label>Max count
                <input type="number" name="max_count" min="2" max="20" inputmode="numeric" value="<?php echo h((string) $values['max_count']); ?>">
            </label>
        </div>
        <label for="play_since">Count plays since <span class="menu-support">(optional, blank = all history)</span></label>
        <input type="date" id="play_since" name="play_since" value="<?php echo h($values['play_since']); ?>">
        <fieldset class="collection-targets-fieldset">
            <legend>Custom targets per count <span class="menu-support">(optional — blank uses formula, 0 clears target)</span></legend>
            <div class="collection-targets-grid">
                <?php
                $editMax = max(2, min(20, (int) ($values['max_count'] ?: 12)));
                $editCustom = is_array($values['custom_targets'] ?? null) ? $values['custom_targets'] : [];
                for ($n = 2; $n <= $editMax; $n++) {
                    $cVal = array_key_exists($n, $editCustom) ? (string) $editCustom[$n] : '';
                    ?>
                    <label>
                        <span><?php echo $n; ?>p</span>
                        <input type="number" name="custom_targets[<?php echo $n; ?>]" min="0" max="99" inputmode="numeric" placeholder="&mdash;" value="<?php echo h($cVal); ?>">
                    </label>
                <?php } ?>
            </div>
        </fieldset>
        <label for="notes">Notes <span class="menu-support">(optional)</span></label>
        <textarea id="notes" name="notes" rows="4" placeholder="Purpose, shelf limit, or curation rules"><?php echo h($values['notes']); ?></textarea>
        <div class="collection-actions">
            <button type="submit">Save collection</button>
            <a href="<?php echo url_for('/collections/show.php?id=' . $id); ?>">Cancel</a>
            <a class="collection-delete-link" href="<?php echo url_for('/collections/delete.php?id=' . $id); ?>">Delete collection</a>
        </div>
    </form>
</main>
<?php include(SHARED_PATH . '/footer.php'); ?>
