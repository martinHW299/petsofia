<?php

/** IDE-only PrestaShop 1.7.8.2 aliases. Never include or deploy. */
if (false) {
abstract class PaymentModule extends PaymentModuleCore
{
}

class Configuration extends ConfigurationCore
{
}

class Tools extends ToolsCore
{
}

class Context extends ContextCore
{
}

abstract class Db extends DbCore
{
}

class Currency extends CurrencyCore
{
}

class OrderHistory extends OrderHistoryCore
{
}

abstract class ObjectModel extends ObjectModelCore
{
}

abstract class Controller extends ControllerCore
{
}

class FrontController extends FrontControllerCore
{
}

class Validate extends ValidateCore
{
}

class ModuleFrontController extends ModuleFrontControllerCore
{
    /** @var Redenlace */
    public $module;

    /** @var Context */
    public $context;

    /** @var array */
    public $errors = array();
}

class Cart extends CartCore
{
}

class CartRule extends CartRuleCore
{
}

class Address extends AddressCore
{
}

class Order extends OrderCore
{
}

class PrestaShopLogger extends PrestaShopLoggerCore
{
}

class Customer extends CustomerCore {}
class Language extends LanguageCore {}
class Shop extends ShopCore {}
class Country extends CountryCore {}
}
