<?php
  // The dropdown follows its own default, independent of the checked Types.
  $default_type = defined('DEFAULT_TYPE') ? (string) DEFAULT_TYPE : null;
  foreach ($type_filter['types'] as $type_name => $id) { ?>
    <option value="<?php echo h($id); ?>"<?php if ((string) $id === $default_type) { echo ' selected'; } ?>>
      <?php echo h($type_name); ?>
    </option>
  <?php } ?>
