<?php
require_once('../../private/initialize.php');
require_login();
require_once(PRIVATE_PATH . '/classes/CuratedCollections.php');

$collectionsApi = new CuratedCollections($db, (int) $_SESSION['user_id']);
$id = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$collection = $id ? $collectionsApi->find($id) : null;
if ($collection === null) {
    error_404();
}
if (is_post_request()) {
    try {
        $collectionsApi->delete($id);
    } catch (OutOfBoundsException $error) {
        error_404();
    }
    $_SESSION['message'] = 'Collection deleted.';
    redirect_to(url_for('/collections/index.php'));
}
$page_title = 'Delete ' . $collection['name'];
include(SHARED_PATH . '/header.php');
?>
<link rel="stylesheet" href="<?php echo url_for('/collections/collections.css?v=1'); ?>">
<main class="collection-page">
    <h1>Delete collection</h1>
    <p>Delete <strong><?php echo h($collection['name']); ?></strong> and its list of <?php echo count($collection['items']); ?> games? The games themselves stay in Keeplore.</p>
    <form method="post" action="<?php echo url_for('/collections/delete.php?id=' . $id); ?>">
        <?php echo csrf_input(); ?>
        <div class="collection-actions">
            <button type="submit">Delete collection</button>
            <a href="<?php echo url_for('/collections/show.php?id=' . $id); ?>">Cancel</a>
        </div>
    </form>
</main>
<?php include(SHARED_PATH . '/footer.php'); ?>
