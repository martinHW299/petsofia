<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class CybersourcePaymentModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function initContent()
    {
        parent::initContent();
        $this->context->smarty->assign('cybersource_checkout_url', $this->context->link->getPageLink('order', true));
        $this->setTemplate('module:cybersource/views/templates/front/payment.tpl');
    }
}
