<?php
require_once('../../private/initialize.php');
require_login();
require_once(PRIVATE_PATH . '/classes/CuratedCollections.php');

if (!is_post_request()) {
    error_404();
}
$collectionsApi = new CuratedCollections($db, (int) $_SESSION['user_id']);
$collectionId = filter_var($_POST['collection_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$itemId = (int) filter_var($_POST['item_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
if (!$collectionId) {
    error_404();
}

try {
    if ($action === 'add') {
        $ids = is_array($_POST['item_ids'] ?? null) ? $_POST['item_ids'] : [];
        $added = $collectionsApi->addItems($collectionId, array_filter($ids, 'is_scalar'));
        $_SESSION['message'] = $added === 1 ? '1 game added.' : $added . ' games added.';
    } elseif ($action === 'update' && $itemId) {
        $changes = [
            'note' => is_string($_POST['note'] ?? null) ? $_POST['note'] : '',
        ];
        if (isset($_POST['shelf']) && is_string($_POST['shelf'])) {
            $changes['shelf'] = $_POST['shelf'];
        }
        $collectionsApi->updateItem($collectionId, $itemId, $changes);
        $_SESSION['message'] = 'Saved.';
    } elseif ($action === 'remove' && $itemId) {
        $collectionsApi->removeItem($collectionId, $itemId);
        $_SESSION['message'] = 'Removed from this collection.';
    } else {
        http_response_code(400);
        exit('Unknown action.');
    }
} catch (OutOfBoundsException $error) {
    error_404();
} catch (InvalidArgumentException $error) {
    $_SESSION['message'] = $error->getMessage();
}

redirect_to(url_for('/collections/show.php?id=' . $collectionId));
