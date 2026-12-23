<?php
/* GUI Plus: one calculation policy across Scheduler and both settings panes. GPL-3.0. */
function gp_usage_control_assets(): void { ?>
<link rel="stylesheet" href="<?php autov('/plugins/gui.plus/css/usagecontrols.css'); ?>">
<script defer src="<?php autov('/plugins/gui.plus/js/usagecontrols.js'); ?>"></script>
<?php }
function gp_usage_controls(bool $scheduler=false): void { ?>
<div class="gp-usage-controls<?=$scheduler?'':' gui-card'?>" data-usage-controls>
  <h3><?=$scheduler?'GUI Plus · ':''?>Share size calculations</h3>
  <p>Keep the storage charts in Explore up to date. Shares, Explore and Unraid’s Scheduler all use these settings.</p>
  <p data-usage-paused hidden>Calculations are paused while GUI Plus is switched off. You can still change these settings.</p>
  <fieldset disabled>
    <legend>Automatic updates</legend>
    <label class="gp-usage-check"><input type="checkbox" data-policy="auto"> Automatically update share sizes</label>
    <div data-usage-when="auto" hidden>
      <p>GUI Plus checks for changes on your array and storage pools while the drives are awake. After a write, it waits before recalculating folder sizes.</p>
      <div class="gp-usage-fields">
        <label>Check for changes every (minutes)<input type="number" min="5" max="1440" step="5" required data-policy="interval"></label>
        <label>Wait after writes (minutes)<input type="number" min="5" max="1440" step="5" required data-policy="quiet"></label>
      </div>
    </div>
  </fieldset>
  <fieldset disabled>
    <legend>Scheduled calculation</legend>
    <p>Recalculate space used and file size for all shares. Set the time using your server’s clock.</p>
    <div class="gp-usage-fields">
      <label>Frequency<select data-policy="frequency"><option value="off">Disabled</option><option value="daily">Daily</option><option value="weekly">Weekly</option><option value="monthly">Monthly</option></select></label>
      <label data-usage-when="weekly" hidden>Day of the week<select data-policy="weekday"><?php foreach(['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'] as $number=>$day): ?><option value="<?=$number?>"><?=$day?></option><?php endforeach; ?></select></label>
      <label data-usage-when="monthly" hidden>Day of the month<select data-policy="day"><?php for($i=1;$i<=31;$i++): ?><option><?=$i?></option><?php endfor; ?></select></label>
      <label data-usage-when="scheduled" hidden>Time<input type="time" data-policy="time" required step="60"></label>
    </div>
    <p data-usage-when="shortMonth" hidden>Months without this date are skipped.</p>
    <div data-usage-when="scheduled" hidden>
      <label class="gp-usage-check"><input type="checkbox" data-policy="wake"> Allow scheduled calculations to spin up sleeping disks</label>
      <p>Leave this unticked to skip sleeping disks and keep their previous figures.</p>
    </div>
  </fieldset>
  <div class="gp-usage-actions">
    <button type="button" data-usage-apply disabled>Apply</button>
    <button type="button" data-usage-revert disabled>Revert</button>
    <button type="button" data-usage-reload hidden>Reload settings</button>
    <span data-usage-message role="status" aria-live="polite">Loading settings…</span>
  </div>
  <dl>
    <div><dt>Next scheduled calculation</dt><dd data-usage-next>Checking…</dd></div>
    <div><dt>Last full calculation</dt><dd data-usage-full>Checking…</dd></div>
    <div><dt>Last attempt</dt><dd data-usage-attempt>Checking…</dd></div>
    <div><dt>Measurement storage</dt><dd data-usage-storage>Checking…</dd></div>
  </dl>
  <p data-usage-status role="status" hidden></p>
  <p data-usage-memory hidden>These figures will be kept until the server restarts.</p>
  <div class="gp-usage-links">
    <a class="localURL" href="/GPExplore" data-usage-manual hidden>Open Explore to calculate now</a>
    <?php if($scheduler): ?><a class="localURL" href="/Settings/GUIPlus#explore">GUI Plus settings</a>
    <?php else: ?><a class="localURL" href="/Settings/Scheduler">Unraid Scheduler</a><?php endif; ?>
  </div>
  <p data-usage-hint hidden>Can’t see the chart? Turn on Storage usage in GUI Plus → Explore, then select Shares on the chart.</p>
</div>
<?php }
