<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class Cybersource extends PaymentModule
{
    const CONFIG_PREVIEW = 'CYBERSOURCE_CHECKOUT_PREVIEW';

    public function __construct()
    {
        $this->name = 'cybersource';
        $this->tab = 'payments_gateways';
        $this->version = '0.1.0';
        $this->author = 'LogicaTI';
        $this->bootstrap = true;
        $this->currencies = true;
        $this->currencies_mode = 'checkbox';
        parent::__construct();
        $this->displayName = $this->l('Cybersource TDC y TDD');
        $this->description = $this->l('Pagos con tarjeta de crédito o débito mediante Cybersource. En preparación.');
        $this->ps_versions_compliancy = array('min' => '1.7.8.2', 'max' => '1.7.8.2');
    }

    public function install()
    {
        return parent::install() && $this->registerHook('paymentOptions')
            && Configuration::updateValue(self::CONFIG_PREVIEW, 0);
    }

    public function uninstall()
    {
        return Configuration::deleteByName(self::CONFIG_PREVIEW) && parent::uninstall();
    }

    public function getContent()
    {
        $output = '';
        if (Tools::isSubmit('submitCybersourcePreview')) {
            $enabled = Tools::getValue('cybersource_preview') === '1' ? 1 : 0;
            if (Configuration::updateValue(self::CONFIG_PREVIEW, $enabled)) {
                $output .= $this->displayConfirmation($this->l('Configuración guardada.'));
            } else {
                $output .= $this->displayError($this->l('No se pudo guardar la configuración.'));
            }
        }
        $action = $this->context->link->getAdminLink('AdminModules', true, array(), array('configure' => $this->name));
        $checked = (int) Configuration::get(self::CONFIG_PREVIEW) === 1 ? ' checked' : '';
        return $output . '<div class="panel"><h3>' . $this->l('Vista previa de pago con tarjeta') . '</h3>'
            . '<p>' . $this->l('Solo para pruebas en staging. Esta opción no procesa pagos ni crea pedidos.') . '</p>'
            . '<form method="post" action="' . Tools::safeOutput($action) . '">'
            . '<label><input type="checkbox" name="cybersource_preview" value="1"' . $checked . '> '
            . $this->l('Mostrar la opción de tarjeta en el checkout') . '</label><br><br>'
            . '<button type="submit" class="btn btn-primary" name="submitCybersourcePreview" value="1">'
            . $this->l('Guardar') . '</button></form></div>';
    }

    public function hookPaymentOptions($params)
    {
        if (!$this->active || (int) Configuration::get(self::CONFIG_PREVIEW) !== 1) {
            return array();
        }
        $option = new PrestaShop\PrestaShop\Core\Payment\PaymentOption();
        $option->setCallToActionText($this->l('Tarjeta de crédito o débito (en preparación)'));
        $option->setAdditionalInformation($this->l('Esta opción aún no procesa pagos. Selecciona otro medio para completar tu compra.'));
        $option->setAction($this->context->link->getModuleLink($this->name, 'payment', array(), true));
        return array($option);
    }
}
