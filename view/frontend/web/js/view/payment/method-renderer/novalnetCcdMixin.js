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
define([
    'jquery',
    'mage/url',
    'mage/translate',
    'Magento_Checkout/js/model/quote',
    'Magento_Checkout/js/checkout-data',
    'mage/loader'
], function ($, urlBuilder, $t, quote, checkoutData) {
    'use strict';

    return function (Component) {
        return Component.extend({
            initialize: function () {
                this._super();
                this.ccdDecision = null;
                this.ccd2 = null;
                this.ccdMountNode = null;
                this.ccdRequestNumber = 0;
                this.ccdRequestKey = null;
                this.ccdRequestError = false;
                this.ccdMessage = '';
                this.ccdLoading = false;
                this.ccdLoaderElement = null;

                this.isChecked.subscribe(function (method) {
                    if (method === this.getCode()) {
                        if (this.ccdRequestError) {
                            this.ccdRequestKey = null;
                            this.ccdRequestError = false;
                        }
                        this.loadCcd();
                    }
                }, this);
                quote.totals.subscribe(this.loadCcd, this);
                quote.billingAddress.subscribe(function () {
                    this.loadCcd();
                    setTimeout(this.loadCcd.bind(this), 0);
                }, this);
                if (quote.guestEmail && typeof quote.guestEmail.subscribe === 'function') {
                    quote.guestEmail.subscribe(this.loadCcd, this);
                }
                var eventNamespace = '.novalnetCcd.' + this.getCode();
                $(document).off(eventNamespace).on('change' + eventNamespace,
                    '#customer-email, input[name="username"], input[name$="[email]"]',
                    this.loadCcd.bind(this));
                $(document).on('languagechange' + eventNamespace, this.loadCcd.bind(this));
                $(document).on('click' + eventNamespace,
                    '.checkout-billing-address .action-update', function () {
                        setTimeout(this.loadCcd.bind(this), 0);
                    }.bind(this));
                return this;
            },

            ccdLang: function () {
                return String(window.LOCALE || (window.checkoutConfig || {}).locale ||
                    document.documentElement.lang || 'en').split(/[-_]/)[0].toLowerCase();
            },

            ccdExempt: function (code, billing) {
                var config = (((window.checkoutConfig || {}).payment) || {})[code] || {},
                    dueDate = config.due_date,
                    days = dueDate === undefined || dueDate === null || dueDate === '' ? 14 : Number(dueDate);
                if (code === 'novalnetInvoice' && days <= 14) {
                    return true;
                }
                return (code === 'novalnetInvoice' ||
                    ((code === 'novalnetInvoiceGuarantee' || code === 'novalnetInvoiceInstalment' ||
                        code === 'novalnetSepaInstalment') && config.allow_b2b_customer == 1)) &&
                    typeof NovalnetUtility !== 'undefined' && typeof NovalnetUtility.isValidCompanyName === 'function' &&
                    NovalnetUtility.isValidCompanyName((billing && billing.company) || '');
            },

            showCcdLoader: function (mountPoint) {
                if (this.ccdLoaderElement && this.ccdLoaderElement[0] === mountPoint[0]) {
                    return;
                }
                this.hideCcdLoader();
                mountPoint.css({position: 'relative', minHeight: '80px'});
                mountPoint.loader({icon: require.toUrl('images/loader-1.gif')});
                mountPoint.loader('show');
                this.ccdLoaderElement = mountPoint;
            },

            hideCcdLoader: function () {
                if (this.ccdLoaderElement) {
                    this.ccdLoaderElement.loader('hide');
                    this.ccdLoaderElement.loader('destroy');
                    this.ccdLoaderElement.css({position: '', minHeight: ''});
                    this.ccdLoaderElement = null;
                }
            },

            loadCcd: function () {
                var self = this,
                    code = this.getCode(),
                    mountPoint = $('#' + code + '-credit-info'),
                    totals = quote.totals(),
                    billing = quote.billingAddress(),
                    checkoutConfig = window.checkoutConfig || {},
                    quoteData = checkoutConfig.quoteData || {},
                    customer = checkoutConfig.customerData || {},
                    email = $.trim($('#customer-email').val() || $('input[name="username"]').val() || '') ||
                        (billing && billing.email) || checkoutData.getInputFieldEmailValue() ||
                        quoteData.customer_email || customer.email ||
                        (typeof quote.guestEmail === 'function' ? quote.guestEmail() : quote.guestEmail) || '',
                    country = (billing && (billing.countryId || billing.country_id)) || '',
                    amount = totals && totals.grand_total,
                    currency = (totals && totals.quote_currency_code) || quoteData.quote_currency_code,
                    cycle = (code === 'novalnetInvoiceInstalment' || code === 'novalnetSepaInstalment') ? $('#' + code + '_cycle').val() : null,
                    company = (billing && billing.company) || '',
                    lang = this.ccdLang(),
                    billingKey = billing ? JSON.stringify([
                        billing.firstname, billing.lastname, billing.company, billing.street,
                        billing.city, billing.postcode, billing.region, billing.regionCode,
                        billing.countryId || billing.country_id, billing.telephone, billing.email
                    ]) : '',
                    requestKey,
                    requestNumber,
                    requestData;

                if (this.isChecked() !== code || !mountPoint.length) {
                    return;
                }

                if (this.ccdExempt(code, billing)) {
                    ++this.ccdRequestNumber;
                    this.ccdLoading = false;
                    this.hideCcdLoader();
                    if (this.ccd2 && typeof this.ccd2.destroy === 'function') {
                        this.ccd2.destroy();
                    }
                    this.ccd2 = null;
                    this.ccdDecision = 'NON_CCD';
                    this.ccdRequestError = false;
                    this.ccdMessage = '';
                    this.ccdRequestKey = JSON.stringify([code, 'NON_CCD', billingKey, lang]);
                    mountPoint.empty();
                    return;
                }
                if (!email || !country || !currency ||
                    ((code === 'novalnetInvoiceInstalment' || code === 'novalnetSepaInstalment') && !cycle)) {
                    ++this.ccdRequestNumber;
                    this.ccdLoading = false;
                    this.hideCcdLoader();
                    this.ccdDecision = null;
                    this.ccdRequestKey = null;
                    this.ccdRequestError = false;
                    this.ccdMessage = '';
                    if (this.ccd2 && typeof this.ccd2.destroy === 'function') {
                        this.ccd2.destroy();
                    }
                    this.ccd2 = null;
                    mountPoint.empty();
                    return;
                }
                requestKey = JSON.stringify([code, amount, currency, email, country, company, billingKey, lang, cycle]);
                if (requestKey === this.ccdRequestKey) {
                    if (this.ccd2) {
                        if (this.ccdMountNode !== mountPoint[0] || !mountPoint.children().length) {
                            this.ccdRequestKey = null;
                        } else {
                            try {
                                this.ccd2.mountAll();
                                return;
                            } catch (error) {
                                this.ccdError();
                                this.ccdRequestKey = null;
                            }
                        }
                    } else if (this.ccdLoading) {
                        this.showCcdLoader(mountPoint);
                        return;
                    } else if (this.ccdDecision === 'NON_CCD') {
                        return;
                    } else if (this.ccdMessage) {
                        mountPoint.text(this.ccdMessage);
                        return;
                    } else {
                        this.ccdRequestKey = null;
                    }
                }
                this.ccdRequestKey = requestKey;
                requestNumber = ++this.ccdRequestNumber;
                this.ccdDecision = null;
                this.ccdRequestError = false;
                this.ccdMessage = '';
                this.ccdLoading = true;

                if (this.ccd2 && typeof this.ccd2.destroy === 'function') {
                    this.ccd2.destroy();
                }
                this.ccd2 = null;
                this.hideCcdLoader();
                mountPoint.empty();
                this.showCcdLoader(mountPoint);

                requestData = {
                    form_key: window.FORM_KEY,
                    payment_method: code,
                    billing_email: email,
                    billing_country: country,
                    billing_company: company,
                    lang: lang,
                    processing_mode: 'EVALUATE'
                };
                if (code === 'novalnetInvoiceInstalment' || code === 'novalnetSepaInstalment') {
                    requestData.instalment_cycle = cycle;
                }

                $.ajax({
                    url: urlBuilder.build('novalnet/secci/contract'),
                    type: 'POST',
                    dataType: 'json',
                    data: requestData
                }).done(function (result) {
                    if (requestNumber !== self.ccdRequestNumber) {
                        return;
                    }
                    if (!result) {
                        self.ccdError();
                        return;
                    }
                    if (result.type === 'NON_CCD') {
                        self.ccdLoading = false;
                        self.hideCcdLoader();
                        self.ccdMessage = '';
                        $('#' + code + '-credit-info').empty();
                        self.ccdDecision = 'NON_CCD';
                    } else if (result.type === 'CCD') {
                        require(['novalnetCcdJs'], function (CcdConstructor) {
                            if (requestNumber !== self.ccdRequestNumber) {
                                return;
                            }
                            var Constructor = window.NovalnetConsumerCreditDirective || CcdConstructor;
                            if (typeof Constructor !== 'function') {
                                self.ccdError();
                                return;
                            }
                            try {
                                self.ccdLoading = false;
                                self.hideCcdLoader();
                                $('#' + code + '-credit-info').empty();
                                self.ccdMessage = '';
                                self.ccd2 = new Constructor({
                                    getFromCustomer: false,
                                    billingEmail: email,
                                    language: lang === 'de' ? 'DE' : 'EN',
                                    methods: [{
                                        payment_type: self.ccdPaymentType,
                                        blockSelector: '#' + code + '-credit-info'
                                    }],
                                    onCheckEligibility: function (context, done) {
                                        done({status: 'SUCCESS', required: true});
                                    },
                                    onFetchDocument: function (context, done) {
                                        self.ccdGenerateDocument(requestData, requestNumber, context, false, done);
                                    },
                                    onSendMail: function (context, done) {
                                        self.ccdGenerateDocument(requestData, requestNumber, context, true, done);
                                    }
                                });
                                var mounted = self.ccd2.mountAll();
                                if (!mounted.length || !mounted[0].mounted) {
                                    self.ccdError();
                                    return;
                                }
                                self.ccdMountNode = $('#' + code + '-credit-info')[0];
                                self.ccdDecision = 'CCD';
                            } catch (error) {
                                self.ccdError();
                            }
                        }, function () {
                            self.ccdError();
                        });
                    } else {
                        self.ccdError();
                    }
                }).fail(function () {
                    if (requestNumber === self.ccdRequestNumber) {
                        self.ccdError();
                    }
                });
            },

            ccdGenerateDocument: function (requestData, requestNumber, context, sendEmail, done) {
                var self = this,
                    data = $.extend({}, requestData, {processing_mode: 'GENERATE'}),
                    request;
                if (requestNumber !== this.ccdRequestNumber || this.isChecked() !== this.getCode() ||
                    (context.signal && context.signal.aborted)) {
                    done({status: 'FAILED'});
                    return;
                }
                request = $.ajax({
                    url: urlBuilder.build(sendEmail ? 'novalnet/secci/sendmail' : 'novalnet/secci/contract'),
                    type: 'POST',
                    dataType: 'json',
                    data: data
                }).done(function (response) {
                    if (requestNumber !== self.ccdRequestNumber ||
                        (context.signal && context.signal.aborted)) {
                        return;
                    }
                    if (sendEmail) {
                        done({status: response && response.ok === true ? 'SUCCESS' : 'FAILED'});
                    } else if (response && response.type === 'CCD' && response.documentUrl) {
                        done({status: 'SUCCESS', pdfUrl: response.documentUrl});
                    } else {
                        done({status: 'FAILED'});
                    }
                }).fail(function () {
                    if (requestNumber === self.ccdRequestNumber &&
                        !(context.signal && context.signal.aborted)) {
                        done({status: 'FAILED'});
                    }
                });
                if (context.signal) {
                    if (context.signal.aborted) {
                        request.abort();
                    } else {
                        context.signal.addEventListener('abort', function () {
                            request.abort();
                        }, {once: true});
                    }
                }
            },

            ccdError: function () {
                this.ccdLoading = false;
                this.hideCcdLoader();
                if (this.ccd2 && typeof this.ccd2.destroy === 'function') {
                    this.ccd2.destroy();
                }
                this.ccd2 = null;
                this.ccdMountNode = null;
                this.ccdDecision = null;
                this.ccdRequestError = true;
            },

            getData: function () {
                var data = this._super();
                data.additional_data = data.additional_data || {};
                data.additional_data[this.getCode() + '_ccd_type'] = this.ccdDecision || '';
                return data;
            },

            placeOrder: function (data, event) {
                if (this.ccdDecision === 'NON_CCD') {
                    return this._super(data, event);
                }
                if (this.ccdDecision !== 'CCD' || !this.ccd2 ||
                    !this.ccd2.hasMethod(this.ccdPaymentType) ||
                    !this.ccd2.canProceed(this.ccdPaymentType)) {
                    return false;
                }
                return this._super(data, event);
            }
        });
    };
});
