<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class CybersourcePaymentModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function setMedia()
    {
        parent::setMedia();
        $this->registerJavascript('module-cybersource-microform', 'modules/cybersource/views/js/microform.js', array('position' => 'bottom', 'priority' => 150));
        $this->registerStylesheet('module-cybersource-microform', 'modules/cybersource/views/css/microform.css');
    }

    public function initContent()
    {
        parent::initContent();
        header('Cache-Control: no-store, private');
        require_once _PS_MODULE_DIR_ . 'cybersource/classes/CybersourceCheckoutGuard.php';
        if (!CybersourceCheckoutGuard::valid($this->context, $this->module)) {
            Tools::redirect($this->context->link->getPageLink('order', true));
            return;
        }
        $this->context->smarty->assign(array(
            'cybersource_checkout_url' => $this->context->link->getPageLink('order', true),
            'cybersource_api_url' => $this->context->link->getModuleLink('cybersource', 'microform', array(), true),
            'cybersource_csrf' => Tools::getToken(false),
        ));
        $this->setTemplate('module:cybersource/views/templates/front/payment.tpl');
    }
}
