<?php

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/kept_status.php';
require_once __DIR__ . '/app_day.php';
require_once __DIR__ . '/classes/Items.php';

/**
 * The Item form: the Item fields Create Item and Edit Item share, rendered
 * from one field list and read back into the Items module's input.
 *
 * item_form_html() takes the form's mode, 'create' or 'edit', and prepared
 * form data. The Item's values are the stored Item (or item_form_create_values())
 * with the typed values laid over it after a rejected save. Tags may be a list
 * (stored) or the typed string. Every value is escaped. An Interaction
 * frequency the Item does not have of its own, including a blank post,
 * leaves the value empty and shows the owner's default use interval as
 * the placeholder. The hint says a blank keeps following that default.
 *
 * Create only: Name autofocuses; the BGG lookup panel follows Name, with
 * the owner's Type for BoardGameGeek items, a hidden picture and link, and
 * the picture preview; Notes then Tags close the form.
 * Edit only: To get rid of, Secondary collection, the visible BoardGameGeek
 * link, the Name input marked keep so a match does not replace it, and the
 * BGG vote basis under each BGG-filled field.
 *
 * Every checkbox posts an explicit 0 through a hidden input, so
 * item_form_input() needs no mode. The caller supplies owned Type choices
 * and, on Create, the configured fallback and the Type for BoardGameGeek items.
 */

/** Each posted field and the Items module's input key it fills. */
const ITEM_FORM_FIELDS = [
  'Title' => 'Title', 'type' => 'type_id', 'tags' => 'tags', 'Acq' => 'Acq',
  'interaction_frequency_days' => 'interaction_frequency_days',
  'SS' => 'SS', 'age' => 'Age', 'MnP' => 'MnP', 'MxP' => 'MxP', 'MnT' => 'MnT', 'MxT' => 'MxT',
  'Yr' => 'Yr', 'Notes' => 'Notes', 'image_url' => 'image_url',
  'bgg_url' => 'bgg_url', 'bgg_player_votes' => 'bgg_player_votes',
  'bgg_age_basis' => 'bgg_age_basis', 'BGG_Rat' => 'BGG_Rat',
  'is_kept' => 'is_kept', 'to_get_rid_of' => 'to_get_rid_of',
  'is_in_secondary_collection' => 'is_in_secondary_collection',
];

/** A posted Item form as the Items module's input. Fields it doesn't carry stay missing. */
function item_form_input(array $form): array {
  $input = [];
  foreach (ITEM_FORM_FIELDS as $field => $key) {
    if (array_key_exists($field, $form)) {
      $input[$key] = $form[$field];
    }
  }
  return $input;
}

/** Keep submitted values that can be displayed in their fields after a refusal. */
function item_form_draft(array $item, array $input): array {
  return array_replace($item, array_filter($input, static fn ($value, $field) =>
    $value === null || is_scalar($value) || ($field === 'tags' && is_array($value)),
    ARRAY_FILTER_USE_BOTH
  ));
}

/** Create Item's starting values: the Items module's defaults, today's date and blanks. */
function item_form_create_values(): array {
  return [
    'Title' => '', 'type_id' => null, 'tags' => '', 'Acq' => app_today(),
    'interaction_frequency_days' => null, 'Yr' => '', 'Notes' => '', 'image_url' => '',
    'bgg_url' => '', 'bgg_player_votes' => '', 'bgg_age_basis' => '', 'BGG_Rat' => '',
  ] + Items::DEFAULTS;
}

/**
 * @param array{item: array, default_interval: float, types: array, default_type_id?: int, bgg_default_type?: ?array} $form
 */
function item_form_html(string $mode, array $form): string {
  if (!in_array($mode, ['create', 'edit'], true)) {
    throw new InvalidArgumentException("Unknown Item form mode: {$mode}");
  }
  $create = $mode === 'create';
  $item = $form['item'];
  $type_id = $item['type_id'] ?? '';
  $type_ids_by_name = array_column($form['types'], 'id', 'name');
  $bgg_default_type = null;
  $bgg_form_default_type_id = '';
  if ($create) {
    $bgg_default_type = $form['bgg_default_type'] ?? null;
    $bgg_form_default_type_id = $form['default_type_id'] ?? '';
    if ($type_id === '') {
      $type_id = $bgg_form_default_type_id;
    }
  }
  $value = fn($key) => h((string) ($item[$key] ?? ''));
  $checkbox = function ($name, $label, $checked, $span = false) {
    return '<div class="form-field form-field-check' . ($span ? ' form-field-span' : '') . '">'
      . '<input type="hidden" name="' . $name . '" value="0" />'
      . '<input type="checkbox" name="' . $name . '" id="' . $name . '" value="1"' . ($checked ? ' checked' : '') . ' />'
      . '<label for="' . $name . '">' . $label . ' (Checked means yes)</label></div>';
  };
  $tags = $item['tags'] ?? '';
  $tags = is_array($tags) ? implode(', ', $tags) : (string) $tags;
  $tags_field = '<div class="form-field' . ($create ? ' form-field-span' : '') . '">
        <label for="tags">Tags (comma-separated)</label>
        <input type="text" name="tags" id="tags" value="' . h($tags) . '" placeholder="portable, beach-safe, two-player, party" />
      </div>';
  $basis = fn($group, $id) => $create ? '' : item_bgg_field_basis_html($item, $group, $id);
  $bgg_link = h(normalize_item_bgg_url($item['bgg_url'] ?? ''));
  $hand_edits = item_bgg_hand_edit_clears();
  $clears = function ($id) use ($hand_edits) {
    if (!isset($hand_edits[$id])) {
      return '';
    }
    return ' data-bgg-clears="' . h(implode(' ', $hand_edits[$id])) . '"';
  };
  // What the lookup fills besides the visible fields: the vote basis and BGG's average.
  // The average is replaced by a match, including cleared when the match has none.
  $bgg_basis_inputs = '<input type="hidden" name="bgg_player_votes" id="bgg_player_votes" value="' . $value('bgg_player_votes') . '">
        <input type="hidden" name="bgg_age_basis" id="bgg_age_basis" value="' . $value('bgg_age_basis') . '">
        <input type="hidden" name="BGG_Rat" id="BGG_Rat" data-bgg-replace value="' . h((string) (bgg_overall_rating_text($item['BGG_Rat'] ?? null) ?? '')) . '">' . "\n";
  $interval = $item['interaction_frequency_days'] ?? null;
  $own_interval = $interval !== null && trim((string) $interval) !== '';

  ob_start();
?>
      <div class="form-field form-field-span">
        <label for="Title">Name</label>
        <input type="text" name="Title" id="Title"<?php if ($create) { ?> autofocus<?php } ?> value="<?php echo $value('Title'); ?>"<?php if (!$create) { ?> data-bgg-keep<?php } ?> />
      </div>
<?php if ($create) { ?>

      <div class="form-field form-field-span">
        <?php
          include SHARED_PATH . '/bgg_lookup_panel.php';
          $preview_url = normalize_item_image_url($item['image_url'] ?? '');
        ?>
        <input type="hidden" name="image_url" id="image_url" data-bgg-replace data-bgg-preview="itemPicturePreview" value="<?php echo h($preview_url); ?>">
        <input type="hidden" name="bgg_url" id="bgg_url" value="<?php echo $bgg_link; ?>"<?php echo $clears('bgg_url'); ?>>
        <?php echo $bgg_basis_inputs; ?>
        <img id="itemPicturePreview" class="item-picture-preview"
          alt="<?php echo $preview_url !== '' ? $value('Title') . ' cover' : ''; ?>"
          <?php if ($preview_url !== '') { ?>src="<?php echo h($preview_url); ?>"<?php } else { ?>hidden<?php } ?>
          referrerpolicy="no-referrer">
      </div>
<?php } ?>

      <?php echo $checkbox('is_kept', 'Kept?', artifact_is_kept($item)); ?>

<?php if (!$create) { ?>
      <?php echo $checkbox('to_get_rid_of', 'To Get Rid Of?', (string) ($item['to_get_rid_of'] ?? '') === '1'); ?>

<?php } ?>
      <div class="form-field">
        <?php require SHARED_PATH . '/artifact_type_search.php'; ?>
      </div>

<?php if (!$create) { echo $tags_field; ?>

<?php } ?>
      <div class="form-field">
        <label for="Acq">Tracking Start Date</label>
        <input type="date" name="Acq" id="Acq" value="<?php echo $value('Acq'); ?>" />
      </div>

      <div class="form-field">
        <label for="interaction_frequency_days">Interaction Frequency (Days)</label>
        <input type="number" step="0.1" name="interaction_frequency_days" id="interaction_frequency_days"
          onwheel="this.blur()"
          aria-describedby="interaction_frequency_days-hint"
          placeholder="<?php echo h((string) $form['default_interval']); ?>"
          value="<?php echo $own_interval ? h((string) $interval) : ''; ?>"
        >
        <p id="interaction_frequency_days-hint" class="form-field-hint">Leave this blank to follow your default. It keeps following that default after you change it.</p>
      </div>

      <div class="form-field">
        <label for="SS">Sweet Spot(s)</label>
        <input type="text" name="SS" id="SS" aria-describedby="<?php echo $create ? 'ss-hint' : 'SS-bgg-basis'; ?>" value="<?php echo $value('SS'); ?>"<?php echo $clears('SS'); ?>>
<?php if ($create) { ?>
        <p id="ss-hint" class="form-field-hint">Ideal player counts, comma-separated. Example: 2, 3, 4</p>
<?php } ?>
        <?php echo $basis('sweet_spot', 'SS'); ?>
      </div>

      <div class="form-field">
        <label for="age">Minimum Age</label>
        <input type="number" name="age" id="age"<?php if (!$create) { ?> aria-describedby="age-bgg-basis"<?php } ?> value="<?php echo $value('Age'); ?>"<?php echo $clears('age'); ?>>
        <?php echo $basis('age', 'age'); ?>
      </div>

      <div class="form-field">
        <label for="MnP">Minimum User Count</label>
        <input type="number" name="MnP" id="MnP"<?php if (!$create) { ?> aria-describedby="MnP-bgg-basis"<?php } ?> value="<?php echo $value('MnP'); ?>"<?php echo $clears('MnP'); ?>>
        <?php echo $basis('players', 'MnP'); ?>
      </div>

      <div class="form-field">
        <label for="MxP">Maximum User Count</label>
        <input type="number" name="MxP" id="MxP"<?php if (!$create) { ?> aria-describedby="MxP-bgg-basis"<?php } ?> value="<?php echo $value('MxP'); ?>"<?php echo $clears('MxP'); ?>>
        <?php echo $basis('players', 'MxP'); ?>
      </div>

      <div class="form-field">
        <label for="MnT">Minimum Time</label>
        <input type="number" name="MnT" id="MnT" value="<?php echo $value('MnT'); ?>">
      </div>

      <div class="form-field">
        <label for="MxT">Maximum Time</label>
        <input type="number" name="MxT" id="MxT" value="<?php echo $value('MxT'); ?>">
      </div>

      <div class="form-field">
        <label for="Yr">Year</label>
        <input type="number" name="Yr" id="Yr" min="1" max="9999" step="1" value="<?php echo $value('Yr'); ?>">
      </div>
<?php if (!$create) { ?>

      <div class="form-field form-field-span">
        <?php include SHARED_PATH . '/bgg_lookup_panel.php'; ?>
        <?php echo $bgg_basis_inputs; ?>
        <label for="bgg_url">BoardGameGeek Link</label>
        <input type="url" name="bgg_url" id="bgg_url" maxlength="1024"
          placeholder="https://boardgamegeek.com/boardgame/..."
          value="<?php echo $bgg_link; ?>"<?php echo $clears('bgg_url'); ?>
        >
      </div>

      <?php echo $checkbox('is_in_secondary_collection', 'Kept in Secondary Collection?', artifact_is_in_secondary_collection($item), true); ?>
<?php } ?>

      <div class="form-field form-field-span">
        <label for="Notes">Notes</label>
        <textarea name="Notes" id="Notes" cols="30" rows="<?php echo $create ? 5 : 10; ?>"><?php echo $value('Notes'); ?></textarea>
      </div>
<?php if ($create) { ?>

      <?php echo $tags_field; ?>
<?php } ?>
<?php
  return ob_get_clean();
}
