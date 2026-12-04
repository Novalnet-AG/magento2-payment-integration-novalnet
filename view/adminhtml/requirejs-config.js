/**
 * Novalnet payment extension
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Novalnet End User License Agreement
 * that is bundled with this package in the file LICENSE.txt
 *
 * DISCLAIMER
 *
 * If you wish to customize Novalnet payment extension for your needs,
 * please contact technic@novalnet.de for more information.
 *
 * @category   Novalnet
 * @package    Novalnet_Payment
 * @copyright  Copyright (c) Novalnet AG
 * @license    https://www.novalnet.de/payment-plugins/kostenlos/lizenz
 */
var config = {
    map: {
        '*': {
            novalnetSepaFormJs: 'Novalnet_Payment/js/novalnetSepa',
            novalnetInvoiceFormJs: 'Novalnet_Payment/js/novalnetInvoice',
            novalnetCcFormJs:   'Novalnet_Payment/js/novalnetCc',
            novalnetUtilityJs:   'https://cdn.novalnet.de/js/v2/NovalnetUtility.js',
            novalnetCcdJs: 'https://cdn.novalnet.de/js/v2/ccd.lib.v2.js'
        }
    }
};
