<?php
/**
 * Page shown when the order is confirmed: goes to the RENOVAX Payments page, or says why it cannot.
 *
 * @package RENOVAX Payments for HikaShop
 * @license GNU/GPLv2 or later
 */
defined('_JEXEC') or die('Restricted access');

use Joomla\CMS\Language\Text;

$url = htmlspecialchars((string)$this->pay_url, ENT_QUOTES, 'UTF-8');
?><div class="hikashop_renovaxpayments_end" id="hikashop_renovaxpayments_end">
<?php if($url === '') { ?>
	<p class="alert alert-danger"><?php echo Text::_('RENOVAX_PAYMENT_FAILED'); ?></p>
<?php } else { ?>
	<p class="hikashop_renovaxpayments_end_message"><?php
		echo Text::sprintf('PLEASE_WAIT_BEFORE_REDIRECTION_TO_X', htmlspecialchars((string)$this->payment_name, ENT_QUOTES, 'UTF-8')), '<br/>', Text::_('CLICK_ON_BUTTON_IF_NOT_REDIRECTED');
	?></p>
	<a id="hikashop_renovaxpayments_button" class="btn btn-primary" href="<?php echo $url; ?>"><?php echo Text::_('PAY_NOW'); ?></a>
	<script type="text/javascript">window.location.href = document.getElementById('hikashop_renovaxpayments_button').href;</script>
<?php } ?>
</div>
