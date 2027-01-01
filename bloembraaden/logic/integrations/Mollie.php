<?php

declare(strict_types=1);

namespace Bloembraaden;

class Mollie extends PaymentServiceProvider implements PaymentServiceProviderInterface
{
    private const GATEWAY_URL = 'https://api.mollie.com/v2/';

    public function getFieldNames(): array
    {
        return array(
            'returnUrl' => 'Return url (after payment)',
            'cancelUrl' => 'Return url when no payment is done',
            'api_key' => 'The api key used for authorization',
            'default_src' => 'Space separated list of domain names for CSP header',
        );
    }

    public function beginTransaction(Order $order, Instance $instance): ?string
    {
        // https://docs.mollie.com/reference/v2/payments-api/create-payment
        $out = $order->getOutputFull();
        // set a valid billing country
        if (false === isset($out->billing_address_country_iso2) || '' === trim($out->billing_address_country_iso2)) {
            // default set to same as shipping
            $out->billing_address_country_iso2 = $out->shipping_address_country_iso2;
        }
        $shipping_street = str_replace(
            '  ', '',
            $out->shipping_address_street . ' ' .
            $out->shipping_address_street_addition . ' ' .
            $out->shipping_address_number . ' ' .
            $out->shipping_address_number_addition
        );
        $billing_street = str_replace(
            '  ', '',
            $out->billing_address_street . ' ' .
            $out->billing_address_street_addition . ' ' .
            $out->billing_address_number . ' ' .
            $out->billing_address_number_addition
        );
        $instance_domain = str_replace('.test', '.io', $instance->getDomain(true));
        // @since 0.32.3 the values from the database are html, mollie gets the plain text, properly encoded as json
        $data = json_encode(array(
            'amount' => array(
                'currency' => 'EUR',
                'value' => number_format($order->getGrandTotal(), 2, '.', ''),
            ),
            'description' => Help::unescape("$out->order_number {$instance->getName()}"),
            'redirectUrl' => (string)$this->getFieldValue('returnUrl'),
            'webhookUrl' => "$instance_domain/__action__/payment_status_update",
            'cancelUrl' => (string)$this->getFieldValue('cancelUrl'),
            'shippingAddress' => array(
                'country' => Help::unescape($out->shipping_address_country_iso2),
                'city' => Help::unescape($out->shipping_address_city),
                'postalCode' => Help::unescape($out->shipping_address_postal_code),
                'streetAndNumber' => Help::unescape($shipping_street),
            ),
            'billingAddress' => array(
                'country' => Help::unescape($out->billing_address_country_iso2),
                'city' => Help::unescape($out->billing_address_city),
                'postalCode' => Help::unescape($out->billing_address_postal_code),
                'streetAndNumber' => Help::unescape($billing_street),
            ),
        ));
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => self::GATEWAY_URL . 'payments',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $data,
            CURLOPT_HTTPHEADER => array(
                'Accept: application/json',
                'Authorization: Bearer ' . $this->getFieldValue('api_key'),
                'Content-type: application/json',
            ),
        ));
        $result = curl_exec($curl);
        // receives a _links.checkout in the response by Mollie to redirect the client to, but we build that ourselves in javascript
        $error_message = curl_error($curl);
        $status_code = curl_getinfo($curl, CURLINFO_HTTP_CODE); //get status code
        unset($curl);
        if ($error_message) {
            $this->addError($error_message);
            $this->addMessage(__('Payment request generated an error on the server.', 'peatcms'), 'error');
        } else {
            $return_object = json_decode($result);
            if ($status_code >= 400) {
                if (0 === json_last_error()) {
                    $this->addError($return_object->detail ?? $return_object->title ?? 'ERROR');
                } else {
                    $this->addError($result);
                }
                $this->addMessage(sprintf(__('Payment request was bad (status %s).', 'peatcms'), $status_code), 'error');
            } else { // status code must be 200...
                if (0 === json_last_error()) {
                    return $return_object->id;
                } else {
                    $this->addError($result);
                    $this->addMessage(__('Payment response was not recognized.', 'peatcms'), 'error');
                }
            }
        }

        return null;
    }

    public function getPaymentByPaymentId(string $payment_id): ?\stdClass
    {
        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => self::GATEWAY_URL . "payments/$payment_id",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_HTTPHEADER => array(
                'Accept: application/json',
                'Authorization: Bearer ' . $this->getFieldValue('api_key'),
                'Content-type: application/json',
            ),
        ));
        $result = curl_exec($curl);
        // receives a resource (payment object) with status and amount etc.
        $err = curl_error($curl);
        $status_code = curl_getinfo($curl, CURLINFO_HTTP_CODE); //get status code
        unset($curl);
        if ($err) {
            $this->addError($err);
            $this->addMessage(__('Payment request generated an error on the server.', 'peatcms'), 'error');
        } else {
            $return_object = json_decode($result);
            if ($status_code >= 400) {
                if (json_last_error() === 0) {
                    $this->addError($return_object->detail ?? $return_object->title ?? var_export($return_object, true));
                } else {
                    $this->addError($result);
                }
                $this->addMessage(sprintf(__('Payment request was bad (status %s).', 'peatcms'), $status_code), 'error');
            } elseif (json_last_error() === 0) {
                return $return_object;
            } else {
                $this->addError($result);
                $this->addMessage(__('Payment response was not recognized.', 'peatcms'), 'error');
            }
        }

        return null;
    }

//    public function checkPaymentStatusByPaymentId(string $payment_id): int
//    {
//        if (($result = $this->getPaymentByPaymentId($payment_id))) {
//            if ('paid' === $result->status) return PaymentServiceProviderInterface::STATUS_PAID;
//            if (in_array($result->status, array('open', 'pending', 'authorized'))) return PaymentServiceProviderInterface::STATUS_PENDING;
//        }
//
//        return PaymentServiceProviderInterface::STATUS_UNPAID;
//    }

    public function updatePaymentStatus(\stdClass $payload): bool
    {
        if (true === is_string($payload->id ?? null) && 1 === preg_match('/^[\w-]+$/D', $payload->id)) { // is used in a url
            $payment_id = $payload->id;
            // get the status of this payment id from mollie https://docs.mollie.com/reference/v2/payments-api/get-payment
            if (($result = $this->getPaymentByPaymentId($payment_id))) {
                $log_id = $this->logPaymentStatus($result);
                $amount = (float)($result->amount->value ?? 0);
                $status = strtolower($result->status);
                // get the order having this payment_id
                if (($order_row = db()->getOrderByPaymentTrackingId($payment_id))) {
                    $order_update_array = array(
                        'payment_status' => $status,
                    );
                    $order_id = $order_row->order_id;
                    if ('paid' === $status) {
                        // check if the amount is more or less ok
                        if ((($amount + 1.0) * 100) < $order_row->amount_grand_total) {
                            // if not, override the status
                            $order_update_array = array(
                                'payment_status' => 'wrong amount',
                            );
                        } else {
                            $order_update_array = array_merge($order_update_array, array(
                                'payment_confirmed_bool' => true,
                                'payment_confirmed_date' => 'NOW()',
                                'payment_live_flag' => 'live' === ($result->mode ?? null), // false when paid in test mode
                            ));
                        }
                    }
                    // update the log entry
                    db()->updateColumns('_payment_status_update', array(
                        'bool_processed' => true,
                        'date_processed' => 'NOW()',
                        'order_id' => $order_id,
                        'amount' => (int)($amount * 100),
                    ), $log_id);
                    // update the status in the order
                    return db()->updateElement(new Type('order'), $order_update_array, $order_id);
                } else {
                    $this->addError(sprintf('%s->updatePaymentStatus no order found.', 'Mollie'));
                }
            } else {
                $this->addError(sprintf('%s->updatePaymentStatus could not get payment status.', 'Mollie'));
            }
        } else {
            $this->addError(sprintf('%s->updatePaymentStatus missing or invalid id in payload.', 'Mollie'));
        }

        return true; // recommended by Mollie to always return status 200 ok if you processed the webhook
    }
}