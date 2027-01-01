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

$anchor = '';
try {
    if ($action === 'add') {
        $ids = is_array($_POST['item_ids'] ?? null) ? $_POST['item_ids'] : [];
        $added = $collectionsApi->addItems($collectionId, array_filter($ids, 'is_scalar'));
        $_SESSION['message'] = $added === 1 ? '1 game added.' : $added . ' games added.';
    } elseif ($action === 'add_occasion' && $itemId) {
        $collectionsApi->saveOccasionBuy(
            $collectionId,
            $itemId,
            is_string($_POST['note'] ?? null) ? $_POST['note'] : '',
            is_string($_POST['buy_links'] ?? null) ? $_POST['buy_links'] : ''
        );
        $_SESSION['message'] = 'Occasion-buy saved.';
        $anchor = '#collection-occasion-buys';
    } elseif ($action === 'save_targets') {
        $targets = is_array($_POST['custom_targets'] ?? null) ? $_POST['custom_targets'] : [];
        $collectionsApi->saveCustomTargets($collectionId, $targets);
        $_SESSION['message'] = 'Custom targets saved.';
    } elseif ($action === 'clear_targets') {
        $collectionsApi->saveCustomTargets($collectionId, []);
        $_SESSION['message'] = 'Custom target overrides cleared.';
    } elseif ($action === 'promote_front' && $itemId) {
        $collectionsApi->updateItem($collectionId, $itemId, ['shelf' => 'front']);
        $_SESSION['message'] = 'Moved to Front shelf.';
    } elseif ($action === 'update' && $itemId) {
        $changes = [];
        if (array_key_exists('note', $_POST) && is_string($_POST['note'])) {
            $changes['note'] = $_POST['note'];
        }
        if (isset($_POST['shelf']) && is_string($_POST['shelf'])) {
            $changes['shelf'] = $_POST['shelf'];
        }
        if (array_key_exists('buy_links', $_POST) && is_string($_POST['buy_links'])) {
            $changes['buy_links'] = $_POST['buy_links'];
        }
        $collectionsApi->updateItem($collectionId, $itemId, $changes);
        $_SESSION['message'] = 'Saved.';
        if (($_POST['return_anchor'] ?? '') === 'collection-occasion-buys') {
            $anchor = '#collection-occasion-buys';
        }
    } elseif ($action === 'remove' && $itemId) {
        $collectionsApi->removeItem($collectionId, $itemId);
        $_SESSION['message'] = 'Removed from this collection.';
        if (($_POST['return_anchor'] ?? '') === 'collection-occasion-buys') {
            $anchor = '#collection-occasion-buys';
        }
    } else {
        http_response_code(400);
        exit('Unknown action.');
    }
} catch (OutOfBoundsException $error) {
    error_404();
} catch (InvalidArgumentException $error) {
    $_SESSION['message'] = $error->getMessage();
    if ($action === 'add_occasion' || ($_POST['return_anchor'] ?? '') === 'collection-occasion-buys') {
        $anchor = '#collection-occasion-buys';
    }
}

redirect_to(url_for('/collections/show.php?id=' . $collectionId) . $anchor);
