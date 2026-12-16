<?php
if ( ! defined('ABSPATH') ) {
	exit;
}

// WooCommerce extracts these arguments from OmnivaLt_Emails::send_tracking_alert().
/** @var WC_Order $order */
/** @var WC_Emails $email */
/** @var array $tracking_events */
$alert_labels = array(
	'returning' => __('Shipment returning', 'omnivalt'),
	'missing' => __('Shipment not found in parcel machine', 'omnivalt'),
	'stopped' => __('Shipment movement stopped', 'omnivalt'),
);

$order_number = $order->get_order_number();
$order_url = $order->get_edit_order_url();
/* translators: %s: WooCommerce order number. */
do_action('woocommerce_email_header', sprintf(__('Tracking alert for order #%s', 'omnivalt'), $order_number), $email);
?>
<style type="text/css">
	#outer_wrapper,
	body > #wrapper {
		border-top: 4px solid #ff6600;
	}
	#outer_wrapper,
	#wrapper,
	#inner_wrapper,
	#template_container,
	#template_header,
	#body_content {
		background-color: #ffffff !important;
	}
	#wrapper {
		padding: 0 !important;
	}
	#template_container {
		width: 100% !important;
		max-width: 640px !important;
		border: 0 !important;
		box-shadow: none !important;
	}
	#template_header_image {
		padding: 24px 28px 0 !important;
		text-align: left !important;
	}
	#template_header_image .email-logo-text,
	#template_header_image .email-logo-text a {
		color: #000000 !important;
		font: 600 18px/1.35 "TT Wellingtons", Arial, sans-serif !important;
	}
	#template_header_image p {
		margin: 0 !important;
		text-align: left !important;
	}
	#template_header {
		border: 0 !important;
	}
	#header_wrapper {
		padding: 20px 28px 0 !important;
	}
	#header_wrapper h1 {
		margin: 0 !important;
		color: #000000 !important;
		font: 500 20px/1.35 "TT Wellingtons", Arial, sans-serif !important;
		letter-spacing: normal !important;
		text-align: left !important;
	}
	#body_content_inner_cell,
	#body_content > table > tr > td,
	#body_content > table > tbody > tr > td {
		padding: 24px 28px 0 !important;
	}
	#template_footer #credit {
		border: 0 !important;
		padding: 18px 28px 24px !important;
	}
	#template_footer #credit,
	#template_footer #credit a,
	#template_footer #credit p {
		color: #2d2d2d !important;
		font-family: "TT Wellingtons", Arial, sans-serif !important;
		text-align: left !important;
	}
	@media screen and (max-width: 480px) {
		#template_header_image,
		#header_wrapper,
		#body_content_inner_cell,
		#body_content > table > tr > td,
		#body_content > table > tbody > tr > td,
		#template_footer #credit {
			padding-left: 16px !important;
			padding-right: 16px !important;
		}
		.omnivalt-alert-panel {
			padding: 18px !important;
		}
		.omnivalt-alert-title {
			font-size: 24px !important;
		}
		.omnivalt-alert-barcode {
			font-size: 20px !important;
		}
		.omnivalt-alert-order-link {
			display: block !important;
			text-align: center !important;
		}
	}
</style>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%; table-layout:fixed; border-collapse:collapse;">
	<?php foreach ( $tracking_events as $event ) : ?>
		<?php
		if ( ! is_array($event) ) {
			continue;
		}
		$type = isset($event['type']) && is_string($event['type']) ? $event['type'] : '';
		$barcode = isset($event['barcode']) && is_string($event['barcode']) ? $event['barcode'] : '';
		if ( ! isset($alert_labels[$type]) || '' === $barcode ) {
			continue;
		}
		?>
		<tr>
			<td style="padding:0 0 12px;">
				<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%; table-layout:fixed;">
					<tr>
						<td class="omnivalt-alert-panel" align="left" bgcolor="#fbe6d9" style="padding:24px; border-radius:10px; background-color:#fbe6d9; color:#2d2d2d; font-family:'TT Wellingtons',Arial,sans-serif;">
							<h2 class="omnivalt-alert-title" style="margin:0 0 16px; color:#000000; font-family:'TT Wellingtons',Arial,sans-serif; font-size:30px; font-weight:600; line-height:1.2; overflow-wrap:anywhere;"><?php echo esc_html($alert_labels[$type]); ?></h2>
							<p style="margin:0; color:#2d2d2d; font-size:15px; line-height:1.4;"><?php esc_html_e('Tracking number', 'omnivalt'); ?></p>
							<p class="omnivalt-alert-barcode" style="margin:2px 0 0; color:#000000; font-size:24px; font-weight:600; line-height:1.25; word-break:break-word; overflow-wrap:anywhere;"><?php echo esc_html($barcode); ?></p>
						</td>
					</tr>
				</table>
			</td>
		</tr>
	<?php endforeach; ?>
	<?php if ( is_string($order_url) && '' !== esc_url($order_url) ) : ?>
		<tr>
			<td align="left" style="padding:10px 0 24px;">
				<a class="omnivalt-alert-order-link" href="<?php echo esc_url($order_url); ?>" style="display:inline-block; padding:11px 28px; border:1px solid #000000; border-radius:999px; background-color:#ffffff; color:#000000; font-family:'TT Wellingtons',Arial,sans-serif; font-size:16px; font-weight:600; line-height:22px; text-decoration:none; overflow-wrap:anywhere;">
					<?php
					/* translators: %s: WooCommerce order number. */
					printf(esc_html__('View order #%s', 'omnivalt'), esc_html($order_number));
					?>
				</a>
			</td>
		</tr>
	<?php endif; ?>
	<tr>
		<td style="border-top:1px solid #d9d9d9; font-size:0; line-height:0;">&nbsp;</td>
	</tr>
</table>
<?php do_action('woocommerce_email_footer', $email); ?>
