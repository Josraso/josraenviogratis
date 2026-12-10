<?php
/**
 * josraenviogratis 1.0.7: transportistas de otro módulo (GLS...) gestionados en memoria en 1.7/8,
 * categorías de las reglas en árbol con casillas
 * y texto opcional "A calcular según destino" mientras el carrito no tiene dirección.
 *
 * @author josra
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_0_7($module)
{
    $module->ensureHooks();
    if (Configuration::get('JEG_PENDING_LABEL') === false) {
        Configuration::updateValue('JEG_PENDING_LABEL', 0);
    }

    return true;
}
