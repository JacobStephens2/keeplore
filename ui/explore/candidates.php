<?php // initialize page

  $page_title = 'Candidates';

  require_once('../../private/initialize.php');

  require_login_or_guest();

  $type_filter = type_filter($db, (int) $_SESSION['user_id'], $_SERVER['REQUEST_METHOD'], $_POST, $_SESSION);
  $candidates = candidate_items($db, (int) $_SESSION['user_id'], $type_filter['selected'], [
    'online' => ['showOnlyOnline' => 'only', 'hideOnline' => 'hide'][$_POST['showOnline'] ?? ''] ?? null,
    'exclude_names' => [(string) ($_POST['removeUserByName'] ?? ''), (string) ($_POST['removeUserByNameTwo'] ?? '')],
  ]);
  $default_use_interval = (new Preferences($db, (int) $_SESSION['user_id']))->get()['default_use_interval'];
  $interval_cutoff = app_days_before(app_today(), (float) $default_use_interval);

  include(SHARED_PATH . '/header.php');
  include(SHARED_PATH . '/dataTable.html'); 

?>

<script defer src="candidates.js"></script>
<link rel="stylesheet" href="candidates.css">

<main>

  <h1>
    <?php echo count($candidates) . " " . $page_title; if ($_SERVER['REQUEST_METHOD'] == 'POST') { echo ' Match Search Results'; } ?>
  </h1>

  <form action="candidates.php" method="POST">
    <?php echo csrf_input(); ?>

    <section style="display: flex; gap: 1.2rem">
      <div>      
        <label for="showAll" style="display: inline">Show All</label>
        <input type="radio" name="showOnline" id="showAll" value="showAll"
          <?php if (isset($_POST['showOnline']) && $_POST['showOnline'] == 'showAll') { echo ' checked '; } ?>
        >
      </div>

      <div>      
        <label for="hideOnline" style="display: inline">Hide Online</label>
        <input type="radio" name="showOnline" id="hideOnline" value="hideOnline"
          <?php if (isset($_POST['showOnline']) && $_POST['showOnline'] == 'hideOnline') { echo ' checked '; } ?>
        >
      </div>
      
      <div>
        <label for="showOnlyOnline" style="display: inline">Show Only Online</label>
        <input type="radio" name="showOnline" id="showOnlyOnline" value="showOnlyOnline"
        <?php if (isset($_POST['showOnline']) && $_POST['showOnline'] == 'showOnlyOnline') { echo ' checked '; } ?>
        >
      </div>
    </section>

    <label for="artifactType">Item type</label>
    <section id="artifactType" style="display: flex; flex-wrap: wrap">
      <?php require_once SHARED_PATH . '/artifact_type_checkboxes.php'; ?>
    </section>
    
    <section style="display: flex; gap: 1.3rem">
      <div style="margin-top: 0.6rem">
        <label for="removeUserByName" style="display: inline">Remove User By Name</label>
        <input type="text" name="removeUserByName" id="removeUserByName" style="display: inline"
          value="<?php if (isset($_POST['removeUserByName'])) { echo h($_POST['removeUserByName']); } ?>"
        >
      </div>
      
      <div style="margin-top: 0.6rem">
        <label for="removeUserByNameTwo" style="display: inline">Remove Second User By Name</label>
        <input type="text" name="removeUserByNameTwo" id="removeUserByNameTwo" style="display: inline"
          value="<?php if (isset($_POST['removeUserByNameTwo'])) { echo h($_POST['removeUserByNameTwo']); } ?>"
        >
      </div>
    </section>

    <input type="submit" value="Submit">
  </form>

  <table id="candidates" data-page-length='100' class="list">

    <thead style="position: sticky; top: 0;">
      <tr>
        <th>Type</th>
        <th>Users</th>
        <th>Group and Setting</th>
        <th>Group Date</th>
        <th>Item (<?php echo count($candidates); ?>)</th>
        <th>Recent Use</th>
        <th>SwS</th>
        <th>MnP</th>
        <th>MxP</th>
        <th>AvgT</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($candidates as $row) { ?>
        <tr>
          <td class="type">
            <?php echo h($row['type_name']); ?>
          </td>

          <td class="users">
            <?php echo h(mb_substr((string) $row['Candidate'], 0, 3, 'UTF-8')); ?>
          </td>
          
          <td class="group_and_setting">
            <?php echo h(mb_substr((string) $row['Candidate'], 3, null, 'UTF-8')); ?>
          </td>
          
          <td class="date group_date"<?php if (candidate_date_is_marked($row['CandidateGroupDate'] ?? null, $interval_cutoff)) { echo ' style="color: red;"'; } ?>>
            <?php echo h(substr((string) ($row['CandidateGroupDate'] ?? ''), 0, 10)); ?>
          </td>
          
          <td class="artifact">
            <a href="/artifacts/edit.php?id=<?php echo h(u($row['id'])); ?>">
              <?php echo h($row['Title']); ?>
            </a>
          </td>

          <td class="mostRecentUse date"<?php if (candidate_date_is_marked($row['last_use'] ?? null, $interval_cutoff)) { echo ' style="color: red;"'; } ?>>
            <?php echo h($row['last_use'] ?? ''); ?>
          </td>

          <td class="sweet_spot">
            <?php echo h($row['SS']); ?>
          </td>
          <td class="minimum_players">
            <?php echo h($row['MnP']); ?>
          </td>
          <td class="maximum_players">
            <?php echo h($row['MxP']); ?>
          </td>
          
          <td class="average_time">
            <?php 
              echo h(($row['MnT'] + $row['MxT']) / 2); 
            ?>
          </td>
        </tr>
      <?php } ?>
    </tbody>

  </table>

  <label for="typeOptions">Type Options</label>
  <select id="typeOptions">
    <?php 
      $type = '';
      include(SHARED_PATH . '/artifact_type_options.php'); 
    ?>
  </select>

</main>

<?php include(SHARED_PATH . '/footer.php'); ?>
