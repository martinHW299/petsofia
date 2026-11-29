<?php

/**
 * Static-analysis stubs for installations where the PrestaShop core is not
 * indexed by Intelephense. This file is never included by the module; the
 * false branch also guarantees it cannot declare classes at runtime.
 */
if (false) {
    class ModuleFrontController
    {
        public function initContent()
        {
        }

        public function postProcess()
        {
        }

        public function init()
        {
        }

        public function setMedia()
        {
        }

        public function registerJavascript($id, $path, array $params = array())
        {
        }

        public function registerStylesheet($id, $path, array $params = array())
        {
        }

        public function setTemplate($template)
        {
        }
    }

    class Currency
    {
        /** @var int */
        public $id;

        /** @var string */
        public $iso_code;
    }

    class OrderHistory
    {
        /** @var int */
        public $id_order;

        public function changeIdOrderState($idOrderState, $order)
        {
        }

        public function addWithemail($autoDate = true, $templateVars = false)
        {
        }
    }
}
