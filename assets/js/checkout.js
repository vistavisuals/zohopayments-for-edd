(() => {
    'use strict';

    const cfg = window.zohoPaymentsEddConfig;
    if (!cfg) {
        return;
    }

    let busy = false;

    function setStatus(title, body, onRetry) {
        const container = document.getElementById('zoho-edd-status-container');
        if (!container) {
            return;
        }
        container.hidden = false;
        container.textContent = '';

        const heading = document.createElement('strong');
        heading.textContent = String(title || '');
        container.appendChild(heading);

        const message = document.createElement('p');
        message.style.margin = '4px 0 0';
        message.textContent = String(body || '');
        container.appendChild(message);

        if (typeof onRetry === 'function') {
            const retryBtn = document.createElement('button');
            retryBtn.type = 'button';
            retryBtn.className = 'button';
            retryBtn.style.marginTop = '8px';
            retryBtn.textContent = cfg.i18n.checkStatusBtn;
            retryBtn.addEventListener('click', () => {
                retryBtn.disabled = true;
                onRetry();
            });
            container.appendChild(retryBtn);
        }
    }

    async function postAjax(payload) {
        const response = await fetch(cfg.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
            },
            body: new URLSearchParams(payload),
        });
        return response.json().catch(() => ({}));
    }

    async function pollOrderStatus(orderId, orderKey, attempts = 12) {
        for (let i = 0; i < attempts; i++) {
            try {
                const res = await postAjax({
                    action: 'zoho_payments_edd_order_status',
                    nonce: cfg.nonce,
                    order_id: orderId,
                    order_key: orderKey,
                });
                if (res && res.success && res.data && res.data.status === 'complete' && res.data.redirect_url) {
                    window.location.assign(res.data.redirect_url);
                    return;
                }
                if (res && res.success && res.data && res.data.status === 'failed') {
                    setStatus(cfg.i18n.failedTitle, cfg.i18n.failedBody);
                    return;
                }
            } catch (err) {
                // Retry on transient network errors while waiting for webhook confirmation.
            }
            await new Promise((resolve) => window.setTimeout(resolve, 2000));
        }

        setStatus(cfg.i18n.delayedTitle, cfg.i18n.delayedBody, () => {
            pollOrderStatus(orderId, orderKey, 6);
        });
    }

    function getSelectedGateway(form) {
        const input = form.querySelector('input[name="edd-gateway"]:checked,input[name="edd-gateway"][type="hidden"]');
        return input ? input.value : '';
    }

    async function startCheckout(form) {
        if (busy) {
            return;
        }
        busy = true;

        const submitBtn = form.querySelector('#edd-purchase-button');
        if (submitBtn) {
            submitBtn.disabled = true;
        }

        setStatus(cfg.i18n.processingTitle, cfg.i18n.initializing);

        try {
            const fd = new FormData(form);
            const sessionPayload = {
                action: 'zoho_payments_edd_create_session',
                nonce: cfg.nonce,
                edd_email: fd.get('edd_email') || '',
                edd_first: fd.get('edd_first') || '',
                edd_last: fd.get('edd_last') || '',
                edd_phone: fd.get('edd_phone') || '',
                card_address: fd.get('card_address') || '',
                card_address_2: fd.get('card_address_2') || '',
                card_city: fd.get('card_city') || '',
                card_state: fd.get('card_state') || '',
                card_zip: fd.get('card_zip') || '',
                billing_country: fd.get('billing_country') || '',
            };

            const sessionRes = await postAjax(sessionPayload);
            if (!sessionRes || !sessionRes.success || !sessionRes.data || !sessionRes.data.payments_session_id) {
                throw new Error((sessionRes && sessionRes.data && sessionRes.data.message) || cfg.i18n.genericError);
            }
            if (!window.ZPayments) {
                throw new Error(cfg.i18n.widgetUnavailable);
            }

            const data = sessionRes.data;
            const otherOptions = {
                api_key: cfg.apiKey,
            };
            if (cfg.isTestMode) {
                otherOptions.is_test_mode = true;
            }

            const widget = new window.ZPayments({
                account_id: cfg.accountId,
                domain: cfg.domain || 'IN',
                otherOptions,
            });

            try {
                await widget.requestPaymentMethod({
                    payments_session_id: data.payments_session_id,
                    payment_session_id: data.payments_session_id,
                    amount: data.amount,
                    currency_code: data.currency_code,
                    currency_symbol: data.currency_symbol,
                    description: data.description,
                    reference_number: data.reference_number,
                    address: data.address,
                });
                try {
                    await widget.close();
                } catch (closeErr) {
                    // Ignore close error after successful handoff.
                }
                setStatus(cfg.i18n.processingTitle, cfg.i18n.processingBody);
                await pollOrderStatus(data.order_id, data.order_key);
            } catch (widgetErr) {
                try {
                    await widget.close();
                } catch (closeErr) {
                    // Ignore close error during failure handling.
                }
                if (widgetErr && widgetErr.code === 'widget_closed') {
                    setStatus(cfg.i18n.widgetClosedTitle, cfg.i18n.widgetClosed);
                } else {
                    setStatus(cfg.i18n.failedTitle, (widgetErr && widgetErr.message) || cfg.i18n.failedBody);
                }
            }
        } catch (err) {
            setStatus(cfg.i18n.failedTitle, (err && err.message) || cfg.i18n.genericError);
        } finally {
            busy = false;
            if (submitBtn) {
                submitBtn.disabled = false;
            }
        }
    }

    document.addEventListener('click', (event) => {
        const trigger = event.target && event.target.closest
            ? event.target.closest('#edd-purchase-button,#edd_purchase_form input[type="submit"],#edd_purchase_form button[type="submit"]')
            : null;
        if (!trigger) {
            return;
        }
        const form = trigger.form || trigger.closest('#edd_purchase_form');
        if (!form || form.id !== 'edd_purchase_form' || getSelectedGateway(form) !== cfg.gatewayId) {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        if (typeof form.reportValidity === 'function' && !form.reportValidity()) {
            return;
        }
        startCheckout(form);
    }, true);

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!form || form.id !== 'edd_purchase_form' || getSelectedGateway(form) !== cfg.gatewayId) {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        startCheckout(form);
    }, true);

    if (window.jQuery) {
        window.jQuery(document).on('submit', '#edd_purchase_form', (event) => {
            const form = event.currentTarget;
            if (!form || getSelectedGateway(form) !== cfg.gatewayId) {
                return;
            }
            event.preventDefault();
            event.stopImmediatePropagation();
            startCheckout(form);
        });
    }
})();
