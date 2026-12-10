<?php
/**
 * PrestaShop 1.7/8: transportistas de otro módulo (shipping_external = 1) gestionados "en memoria".
 *
 * Problema: en 1.7/8 el único sitio sin override donde se puede cambiar el porte es el módulo
 * dueño del transportista (external_module_name). En los transportistas de módulos como GLS ese
 * campo no se puede tocar en la base de datos: el módulo los reconoce por él, captura el envío
 * y saca las etiquetas.
 *
 * Solución: Cart::getPackageShippingCost() saca el transportista de una caché estática
 * (Cart::$_carriers) y solo usa ese objeto para pedir el precio. Al empezar cada petición se deja
 * en esa caché una copia del transportista que apunta a este módulo. PrestaShop nos pide el porte
 * a nosotros; nosotros se lo pedimos primero al módulo dueño, exactamente igual que lo haría
 * PrestaShop, y después aplicamos la regla.
 *
 * La base de datos no cambia: el pedido, la lista de transportistas del checkout (que crea sus
 * propios objetos Carrier), displayCarrierExtraContent, las etiquetas, etc. siguen viendo el
 * módulo original. Si la copia no está (caché vaciada, PrestaShop cambia por dentro...), el
 * transportista se cobra con su precio normal: nunca sale un precio raro.
 *
 * En PrestaShop 9 no se usa: allí está el hook actionCartGetPackageShippingCost.
 *
 * @author    josra
 * @copyright josra
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class JosraEnvioGratisProxy
{
    /** @var array|null id_carrier => módulo dueño */
    protected static $targets = null;

    /** @var ReflectionProperty|null|false */
    protected static $prop = null;

    /** @var bool aviso de fallo ya registrado en esta petición */
    protected static $logged = false;

    /**
     * Transportistas (id_carrier sin borrar) que se gestionan en memoria, con su módulo dueño.
     *
     * @return array id_carrier => external_module_name
     */
    public static function targets()
    {
        if (self::$targets !== null) {
            return self::$targets;
        }
        self::$targets = [];
        if (version_compare(_PS_VERSION_, '9.0.0', '>=')) {
            return self::$targets;
        }
        $modes = JosraEnvioGratisCarriers::getModes();
        $refs = [];
        foreach ($modes as $ref => $on) {
            if ((int) $on) {
                $refs[] = (int) $ref;
            }
        }
        if (!$refs) {
            return self::$targets;
        }
        $rows = Db::getInstance()->executeS(
            'SELECT `id_carrier`, `external_module_name`
             FROM `' . _DB_PREFIX_ . 'carrier`
             WHERE `deleted` = 0 AND `shipping_external` = 1
               AND `external_module_name` <> \'\' AND `external_module_name` <> \'' . pSQL(JosraEnvioGratisCarriers::MODULE) . '\'
               AND `id_reference` IN (' . implode(',', $refs) . ')'
        );
        if (is_array($rows)) {
            foreach ($rows as $r) {
                self::$targets[(int) $r['id_carrier']] = (string) $r['external_module_name'];
            }
        }

        return self::$targets;
    }

    /**
     * @param int $idCarrier
     *
     * @return string|null módulo dueño si el transportista se gestiona en memoria
     */
    public static function ownerOf($idCarrier)
    {
        $t = self::targets();

        return isset($t[(int) $idCarrier]) ? $t[(int) $idCarrier] : null;
    }

    public static function reset()
    {
        self::$targets = null;
    }

    /**
     * @return ReflectionProperty|false
     */
    protected static function prop()
    {
        if (self::$prop === null) {
            self::$prop = false;
            try {
                if (property_exists('Cart', '_carriers')) {
                    $p = new ReflectionProperty('Cart', '_carriers');
                    if ($p->isStatic()) {
                        $p->setAccessible(true);
                        self::$prop = $p;
                    }
                }
            } catch (\Throwable $e) {
                self::$prop = false;
            }
        }

        return self::$prop;
    }

    /**
     * ¿Se puede usar en esta tienda? (1.7/8 y Cart::$_carriers existe)
     *
     * @return bool
     */
    public static function supported()
    {
        return version_compare(_PS_VERSION_, '9.0.0', '<') && self::prop() !== false;
    }

    /**
     * Deja (o vuelve a dejar) las copias en la caché de Cart. Es barato: se puede llamar a menudo.
     *
     * @return bool true si todo está en su sitio
     */
    public static function inject()
    {
        $targets = self::targets();
        if (!$targets) {
            return true;
        }
        $p = self::prop();
        if ($p === false) {
            self::log('PrestaShop no tiene Cart::$_carriers: los transportistas de otro módulo se cobran con su precio normal.');

            return false;
        }
        try {
            $cache = $p->getValue();
            if (!is_array($cache)) {
                $cache = [];
            }
            $changed = false;
            foreach ($targets as $idCarrier => $owner) {
                if (isset($cache[$idCarrier]) && $cache[$idCarrier] instanceof Carrier
                    && $cache[$idCarrier]->external_module_name === JosraEnvioGratisCarriers::MODULE) {
                    continue;
                }
                $copy = new Carrier((int) $idCarrier, (int) Configuration::get('PS_LANG_DEFAULT'));
                if (!Validate::isLoadedObject($copy) || (string) $copy->external_module_name !== $owner) {
                    continue;
                }
                $copy->external_module_name = JosraEnvioGratisCarriers::MODULE;
                $cache[$idCarrier] = $copy;
                $changed = true;
            }
            if ($changed) {
                $p->setValue(null, $cache);
            }
        } catch (\Throwable $e) {
            self::log('No se ha podido preparar el porte de los transportistas de otro módulo: ' . $e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Precio que daría el módulo dueño, llamándolo como lo hace Cart::getPackageShippingCostFromModule().
     *
     * @param string $owner
     * @param int $idCarrier
     * @param Cart $cart
     * @param float|bool $shippingCost porte calculado por PrestaShop con los rangos (need_range = 1)
     * @param array|null $products
     * @param bool $external true si es getOrderShippingCostExternal (need_range = 0)
     *
     * @return float|bool
     */
    public static function ownerCost($owner, $idCarrier, $cart, $shippingCost, $products, $external)
    {
        $module = Module::getInstanceByName($owner);
        if (!Validate::isLoadedObject($module)) {
            // Lo mismo que haría PrestaShop si el módulo dueño no está.
            return false;
        }
        if (property_exists($module, 'id_carrier')) {
            $module->id_carrier = (int) $idCarrier;
        }
        if ($external) {
            return method_exists($module, 'getOrderShippingCostExternal')
                ? $module->getOrderShippingCostExternal($cart)
                : false;
        }
        if (method_exists($module, 'getPackageShippingCost')) {
            return $module->getPackageShippingCost($cart, $shippingCost, $products);
        }
        if (method_exists($module, 'getOrderShippingCost')) {
            return $module->getOrderShippingCost($cart, $shippingCost);
        }

        return $shippingCost;
    }

    protected static function log($msg)
    {
        if (self::$logged) {
            return;
        }
        self::$logged = true;
        if (class_exists('PrestaShopLogger')) {
            PrestaShopLogger::addLog('josraenviogratis: ' . $msg, 2, null, 'Module', 0, true);
        }
    }
}
