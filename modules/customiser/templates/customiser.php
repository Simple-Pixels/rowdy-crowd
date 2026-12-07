<?php
/**
 * Customiser markup. The script fills the lists, preview and summary.
 *
 * @package RowdyCrowd
 *
 * @var array<string, mixed> $config Data for the script.
 */

defined( 'ABSPATH' ) || exit;

$rowdy_crowd_steps = array(
	__( 'Glassware', 'rowdy-crowd' ),
	__( 'Design', 'rowdy-crowd' ),
	__( 'Details', 'rowdy-crowd' ),
	__( 'Review', 'rowdy-crowd' ),
);
?>
<div class="rc-custom" data-config="<?php echo esc_attr( (string) wp_json_encode( $config ) ); ?>">
	<noscript><p><?php esc_html_e( 'The product customiser needs JavaScript. Please contact us and we will take your order.', 'rowdy-crowd' ); ?></p></noscript>

	<ol class="rc-custom__steps">
		<?php foreach ( $rowdy_crowd_steps as $rowdy_crowd_index => $rowdy_crowd_step ) : ?>
			<li><button type="button" class="rc-custom__step" data-go="<?php echo (int) $rowdy_crowd_index; ?>"><span class="rc-custom__num"><?php echo (int) $rowdy_crowd_index + 1; ?></span><?php echo esc_html( $rowdy_crowd_step ); ?></button></li>
		<?php endforeach; ?>
	</ol>

	<div class="rc-custom__body">
		<div class="rc-custom__stage">
			<div class="rc-custom__canvas-wrap">
				<canvas class="rc-custom__canvas" width="1000" height="1000" role="img"></canvas>
				<p class="rc-custom__nomockup" role="status" hidden></p>
				<div class="rc-custom__missing" role="status" hidden>
					<p><?php esc_html_e( 'You don’t have any of these in your cart. Would you like to add some?', 'rowdy-crowd' ); ?></p>
					<div class="rc-custom__missing-actions">
						<button type="button" data-action="add-missing"><?php esc_html_e( 'Yes, add some', 'rowdy-crowd' ); ?></button>
						<button type="button" class="rc-custom__missing-no" data-action="dismiss-missing" hidden></button>
					</div>
				</div>
			</div>
			<div class="rc-custom__stage-bar">
				<strong class="rc-custom__stage-name"></strong>
				<div class="rc-custom__dots" data-role="preview-colour" role="group" aria-label="<?php esc_attr_e( 'Glass colour', 'rowdy-crowd' ); ?>"></div>
			</div>
			<div class="rc-custom__thumbs" role="group" aria-label="<?php esc_attr_e( 'Preview on', 'rowdy-crowd' ); ?>"></div>
		</div>

		<div class="rc-custom__panel">
			<section class="rc-custom__view" data-view="0">
				<h3 class="rc-custom__title"><?php esc_html_e( 'Pick your glassware', 'rowdy-crowd' ); ?></h3>
				<p class="rc-custom__lead"><?php esc_html_e( 'Mix as many glass types as you like. One design is printed on all of them.', 'rowdy-crowd' ); ?></p>
				<ul class="rc-custom__glasses"></ul>
			</section>

			<section class="rc-custom__view" data-view="1" hidden>
				<h3 class="rc-custom__title"><?php esc_html_e( 'Add your design', 'rowdy-crowd' ); ?></h3>
				<p class="rc-custom__alert" data-role="staff-note" hidden></p>
				<div class="rc-custom__tabs" role="group" aria-label="<?php esc_attr_e( 'Design type', 'rowdy-crowd' ); ?>">
					<button type="button" class="rc-custom__tab" data-mode="upload" aria-pressed="true"><?php esc_html_e( 'Upload artwork', 'rowdy-crowd' ); ?></button>
					<button type="button" class="rc-custom__tab" data-mode="text" aria-pressed="false"><?php esc_html_e( 'Type a message', 'rowdy-crowd' ); ?></button>
				</div>

				<div data-pane="upload">
					<label class="rc-custom__drop">
						<input type="file" class="rc-custom__file" accept=".pdf,.png,.jpg,.jpeg,.svg,application/pdf,image/png,image/jpeg,image/svg+xml">
						<strong><?php esc_html_e( 'Choose a file or drop it here', 'rowdy-crowd' ); ?></strong>
						<span><?php esc_html_e( 'PDF, PNG, JPG or SVG, print quality (300 dpi). One colour is best, but we can work with more.', 'rowdy-crowd' ); ?></span>
					</label>
					<p class="rc-custom__status" role="status" hidden></p>
					<button type="button" class="rc-custom__link" data-action="clear-file" hidden><?php esc_html_e( 'Remove file', 'rowdy-crowd' ); ?></button>
				</div>

				<div data-pane="text" hidden>
					<label class="rc-custom__label" for="rc-custom-message"><?php esc_html_e( 'Your message', 'rowdy-crowd' ); ?></label>
					<textarea id="rc-custom-message" class="rc-custom__input" rows="3" maxlength="60" placeholder="<?php esc_attr_e( 'Sam & Alex, 2027', 'rowdy-crowd' ); ?>"></textarea>
					<p class="rc-custom__hint"><?php esc_html_e( 'Up to 3 lines and 60 characters.', 'rowdy-crowd' ); ?></p>
					<span class="rc-custom__label"><?php esc_html_e( 'Font', 'rowdy-crowd' ); ?></span>
					<input type="search" class="rc-custom__input rc-custom__font-search" placeholder="<?php esc_attr_e( 'Search fonts', 'rowdy-crowd' ); ?>" aria-label="<?php esc_attr_e( 'Search fonts', 'rowdy-crowd' ); ?>" autocomplete="off">
					<div class="rc-custom__fonts" role="group" aria-label="<?php esc_attr_e( 'Font', 'rowdy-crowd' ); ?>"></div>
					<p class="rc-custom__hint rc-custom__nofonts" hidden></p>
					<p class="rc-custom__hint"><?php esc_html_e( 'Want a custom font?', 'rowdy-crowd' ); ?> <a href="<?php echo esc_url( $config['quoteUrl'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Contact us directly', 'rowdy-crowd' ); ?></a></p>
				</div>

				<span class="rc-custom__label"><?php esc_html_e( 'Print colour', 'rowdy-crowd' ); ?>: <span class="rc-custom__colour-name"></span></span>
				<div class="rc-custom__swatches" role="group" aria-label="<?php esc_attr_e( 'Print colour', 'rowdy-crowd' ); ?>"></div>
				<div id="rc-custom-mix" class="rc-custom__mix" hidden>
				<label class="rc-custom__picker"><input type="color" class="rc-custom__colour-input" value="#000000"><span><?php esc_html_e( 'Pick a colour, or enter CMYK values below', 'rowdy-crowd' ); ?></span></label>
				<fieldset class="rc-custom__cmyk">
					<legend class="rc-custom__sr"><?php esc_html_e( 'CMYK', 'rowdy-crowd' ); ?></legend>
					<?php foreach ( array( 'C', 'M', 'Y', 'K' ) as $rowdy_crowd_channel ) : ?>
						<label><span><?php echo esc_html( $rowdy_crowd_channel ); ?></span><input type="number" class="rc-custom__input" data-cmyk min="0" max="100" step="1" inputmode="numeric"></label>
					<?php endforeach; ?>
				</fieldset>
				<p class="rc-custom__hint"><?php esc_html_e( 'Screen colours are a guide, so print may differ slightly.', 'rowdy-crowd' ); ?></p>
				</div>
				<label class="rc-custom__label" for="rc-custom-size"><?php esc_html_e( 'Design size', 'rowdy-crowd' ); ?>: <output class="rc-custom__size-value">100%</output></label>
				<input id="rc-custom-size" class="rc-custom__size" type="range" min="70" max="125" step="5" value="100">
				<label class="rc-custom__switch">
					<input type="checkbox" class="rc-custom__double">
					<span class="rc-custom__switch-track" aria-hidden="true"></span>
					<span class="rc-custom__switch-text"><strong><?php esc_html_e( 'Print on both sides', 'rowdy-crowd' ); ?> <span class="rc-custom__double-cost"></span></strong><small><?php esc_html_e( 'The same design on the front and back.', 'rowdy-crowd' ); ?></small></span>
				</label>
				<p class="rc-custom__alert" data-role="colour-alert" role="alert" hidden></p>
			</section>

			<section class="rc-custom__view" data-view="2" hidden>
				<h3 class="rc-custom__title"><?php esc_html_e( 'Event details', 'rowdy-crowd' ); ?></h3>
				<label class="rc-custom__label" for="rc-custom-date"><?php esc_html_e( 'When is your event?', 'rowdy-crowd' ); ?></label>
				<input id="rc-custom-date" class="rc-custom__input" type="date" required aria-describedby="rc-custom-date-help">
				<p id="rc-custom-date-help" class="rc-custom__hint">
					<?php
					/* translators: %d: number of days. */
					echo esc_html( sprintf( __( 'Choose a date at least %d days from today.', 'rowdy-crowd' ), $config['minLeadDays'] ) );
					?>
					<a href="<?php echo esc_url( $config['quoteUrl'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Need it sooner? Contact us', 'rowdy-crowd' ); ?></a>
				</p>
				<p class="rc-custom__alert" data-role="date-alert" role="alert" hidden></p>
				<label class="rc-custom__label" for="rc-custom-notes"><?php esc_html_e( 'Anything we should know? (optional)', 'rowdy-crowd' ); ?></label>
				<textarea id="rc-custom-notes" class="rc-custom__input" rows="4" maxlength="500"></textarea>
			</section>

			<section class="rc-custom__view" data-view="3" hidden>
				<h3 class="rc-custom__title"><?php esc_html_e( 'Review your order', 'rowdy-crowd' ); ?></h3>
				<table class="rc-custom__summary"><tbody></tbody></table>
				<dl class="rc-custom__facts"></dl>
				<label class="rc-custom__check">
					<input type="checkbox" class="rc-custom__approve">
					<span><?php esc_html_e( 'I understand payment is taken now, and nothing is printed until Rowdy Crowd has checked and approved my artwork.', 'rowdy-crowd' ); ?></span>
				</label>
			</section>

			<dialog class="rc-custom__prices" aria-labelledby="rc-custom-prices-title">
				<div class="rc-custom__prices-head">
					<h4 id="rc-custom-prices-title"></h4>
					<button type="button" data-action="close-prices" aria-label="<?php esc_attr_e( 'Close', 'rowdy-crowd' ); ?>">&times;</button>
				</div>
				<table><thead></thead><tbody></tbody></table>
				<p class="rc-custom__hint"></p>
			</dialog>

			<div class="rc-custom__footer">
				<p class="rc-custom__message" role="alert" hidden></p>
				<div class="rc-custom__total"><span><?php esc_html_e( 'Estimated total', 'rowdy-crowd' ); ?></span><strong></strong><small><?php esc_html_e( 'ex GST and freight', 'rowdy-crowd' ); ?></small></div>
				<div class="rc-custom__nav">
					<p class="rc-custom__blanks"><?php esc_html_e( 'Just want blanks?', 'rowdy-crowd' ); ?> <a href="<?php echo esc_url( $config['shopUrl'] ); ?>"><?php esc_html_e( 'Click here', 'rowdy-crowd' ); ?></a></p>
					<button type="button" class="rc-custom__back" data-action="back"><?php esc_html_e( 'Back', 'rowdy-crowd' ); ?></button>
					<button type="button" class="rc-custom__next" data-action="next"><?php esc_html_e( 'Next', 'rowdy-crowd' ); ?></button>
				</div>
			</div>
		</div>
	</div>

	<div class="rc-custom__lock" role="alertdialog" aria-modal="true" aria-labelledby="rc-custom-lock-title" aria-describedby="rc-custom-lock-body" hidden>
		<div class="rc-custom__lock-card">
			<h3 id="rc-custom-lock-title"><?php echo esc_html( $config['text']['lockTitle'] ); ?></h3>
			<p id="rc-custom-lock-body"><?php echo esc_html( $config['text']['lockBody'] ); ?></p>
			<div class="rc-custom__lock-actions">
				<a class="rc-custom__lock-checkout" href="<?php echo esc_url( wc_get_checkout_url() ); ?>"><?php echo esc_html( $config['text']['lockCheckout'] ); ?></a>
				<button type="button" class="rc-custom__lock-remove" data-action="lock-remove"><?php echo esc_html( $config['text']['lockRemove'] ); ?></button>
			</div>
		</div>
	</div>
</div>
