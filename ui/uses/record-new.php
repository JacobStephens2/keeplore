<?php // Initialize file

  $page_title = 'Record Use';

  require_once('../../private/initialize.php');
  require_login();

  $formProcessingFile = 'record-new.php';
  $record_use = new RecordUse($db, (int) $_SESSION['user_id']);

  if(is_post_request()) {

    $is_ajax = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
    emit_record_use_response($record_use->submit($_POST, $is_ajax));

  }

  $form = $record_use->form(
    isset($_SESSION['player_id']) ? (int) $_SESSION['player_id'] : null,
    (string) ($_SESSION['FullName'] ?? ''),
    isset($_GET['artifact_id']) ? (int) $_GET['artifact_id'] : null,
    $_SESSION['record_use_group'] ?? null,
    isset($_GET['again'])
  );

  include(SHARED_PATH . '/header.php'); 
?>

<script src="<?php echo url_for('/shared/js/person-pick.js'); ?>"></script>
<script src="<?php echo url_for('/shared/js/item-pick.js'); ?>"></script>
<script type="module" src="modules/searchArtifactsList.js"></script>
<script type="module" src="modules/getUsers.js"></script>
<script type="module" src="modules/addNewUser.js"></script>
<script type="module" src="modules/addNewEntity.js"></script>
<script defer src="record-new.js?v=4"></script>

<main>

  <h1>
    <?php echo $page_title; ?>
  </h1>

  <form action="<?php echo $formProcessingFile; ?>" method="post" class="record-use-page">
    <?php echo csrf_input(); ?>

    <div class="record-use-top">
      <input type="submit" value="Submit">

      <?php if ($form['offerPeople'] !== null) { ?>
        <a class="secondary-link record-again" href="<?php echo $formProcessingFile; ?>?again=1">
          Record another use with this group
        </a>
        <span class="record-again-names"><?php echo h(implode(', ', array_column($form['offerPeople'], 'name'))); ?></span>
      <?php } ?>
    </div>

    <div class="field-head">
      <label for="SearchTitles">Search Items</label>
      <button type="button" id="showNewEntity" class="new-interactor-toggle">
        + New item
      </button>
    </div>
    <input type="search" 
      id="SearchTitles" 
      name="artifact[name]" 
      value="<?php echo h($form['item']['name'] ?? ''); ?>"
      data-userid="<?php echo $_SESSION['user_id']; ?>"
    >
    <input type="hidden" id="SearchTitleSubmission" name="artifact[id]" 
      value="<?php echo h($form['item']['id'] ?? ''); ?>"
    >
    <div class="searchResults" style="display: none;">
      <ul class="searchResults" style="margin-top: 0;"></ul>
    </div>

    <div id="newEntityForm" class="new-interactor-form" style="display: none;">
      <input type="text" id="newEntityTitle" placeholder="Item name" autocomplete="off">
      <button type="button" id="createEntity" class="new-interactor-create">Create &amp; select</button>
      <button type="button" id="cancelNewEntity" class="new-interactor-cancel">Cancel</button>
      <span id="newEntityMsg" class="new-interactor-msg" role="status" aria-live="polite"></span>
    </div>

    <div class="field-head">
      <label for="user0name">People</label>
      <button type="button" id="showNewInteractor" class="new-interactor-toggle">
        + New person
      </button>
    </div>
    <section id="users">
      <?php foreach ($form['people'] as $i => $person) { ?>
        <div class="person-row" id="personRow<?php echo $i; ?>">
          <input
            type="search"
            class="user"
            id="user<?php echo $i; ?>name"
            name="user[<?php echo $i; ?>][name]"
            value="<?php echo h($person['name']); ?>"
            data-userid="<?php echo $_SESSION['user_id']; ?>"
            autocomplete="off"
          >
          <!-- Right after the search so Tab reaches results before the buttons. -->
          <div id="userResultsDiv<?php echo $i; ?>" class="userResults" style="display: none;">
            <ul id="userResults<?php echo $i; ?>" class="userResults"></ul>
          </div>
          <input
            type="hidden"
            id="user<?php echo $i; ?>id"
            name="user[<?php echo $i; ?>][id]"
            value="<?php echo (int) $person['id']; ?>"
          >
          <?php if ($i === 0) { ?>
            <button id="addUser" class="user" type="button" aria-label="Add another person">+</button>
          <?php } else { ?>
            <button class="user remove-user" type="button" aria-label="Remove this person">-</button>
          <?php } ?>
        </div>
      <?php } ?>
    </section>

    <div id="newInteractorForm" class="new-interactor-form" style="display: none;">
      <input type="text" id="newInteractorFirst" placeholder="First name" autocomplete="off">
      <input type="text" id="newInteractorLast" placeholder="Last name" autocomplete="off">
      <button type="button" id="createInteractor" class="new-interactor-create">Create &amp; add</button>
      <button type="button" id="cancelNewInteractor" class="new-interactor-cancel">Cancel</button>
      <span id="newInteractorMsg" class="new-interactor-msg" role="status" aria-live="polite"></span>
    </div>

    <div class="field-pair">
      <div>
        <label for="date">Date</label>
        <input type="date" name="useDate" id="date" 
          value="<?php echo h($form['date']); ?>"
        >
      </div>
      <div>
        <label for="useCount">Number of uses</label>
        <input type="number" name="useCount" id="useCount"
          value="1" min="1" max="<?php echo Uses::MAX_COUNT; ?>" step="1"
        >
      </div>
    </div>

    <label for="Note">Setting</label>
    <input type="text" 
      name="Note" 
      id="Note"
      value="<?php echo h($form['setting']); ?>"
    >

    <label for="NotesTwo">Notes</label>
    <textarea 
      cols="30" 
      rows="3"
      name="NotesTwo" 
      id="NotesTwo"
    ></textarea>

    <input type="submit" value="Submit">

  </form>

</main>

<?php include(SHARED_PATH . '/footer.php'); ?>
