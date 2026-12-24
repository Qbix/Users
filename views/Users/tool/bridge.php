<div class="Users_bridge_tool" data-platform="<?php echo Q_Html::text($platform) ?>">
	<p class="Users_bridge_instructions"><?php echo Q_Html::text($instructions) ?></p>

	<?php if ($code && $platform === 'instagram'): ?>
	<div class="Users_bridge_code"><?php echo Q_Html::text($code) ?></div>
	<?php endif; ?>

	<a class="Users_bridge_button Q_button"
	   href="<?php echo Q_Html::text($platformUrl) ?>"
	   target="_blank"
	   rel="noopener"
	   data-token="<?php echo Q_Html::text($token) ?>">
		<?php echo Q_Html::text($label) ?>
	</a>

	<div class="Users_bridge_status" style="display:none">
		<div class="Users_bridge_status_connecting">Connecting&hellip;</div>
		<div class="Users_bridge_status_connected" style="display:none">Connected!</div>
		<div class="Users_bridge_status_fallback" style="display:none">
			<p>Send us this code in a message:</p>
			<div class="Users_bridge_code"><?php echo Q_Html::text($code) ?></div>
		</div>
	</div>

	<div class="Users_bridge_verify" style="display:none"></div>
</div>
