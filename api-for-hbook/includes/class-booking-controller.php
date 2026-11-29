<?php
/**
 * REST controller: hbook-ai/v1 write-path endpoints (Phase 2).
 *
 * Routes (brief v2 §6 + the Phase 2 discovery endpoint):
 *   POST /quotes                          scope quote
 *   GET  /quotes/{id}                     scope quote
 *   POST /reservations                    scope book
 *   GET  /reservations/{reference}        scope read + reservation access token
 *   GET  /customer-fields                 scope read
 *
 * All safety enforcement (quote binding, guest approval, idempotency, drift
 * guard, rate limits) lives server-side in ReservationService / RequestGuard
 * (brief v2 §8). Errors use the stable envelope of class-rest-controller.php:
 *   {"code": "<stable_id>", "message": "...",
 *    "data": {"status": <http>, "details": ["<stable_id>", ...], ...}}
 * rich error payloads (drift totals, discrepancy bodies) ride along in data.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class BookingController
{
    private HBookBridge $bridge;
    private RequestGuard $guard;
    private ReservationService $service;

    public function __construct(HBookBridge $bridge, RequestGuard $guard, ReservationService $service)
    {
        $this->bridge = $bridge;
        $this->guard = $guard;
        $this->service = $service;
    }

    public function registerRoutes(): void
    {
        \register_rest_route(RestController::NAMESPACE_V1, '/quotes', [
            [
                'methods' => 'POST',
                'callback' => [$this, 'createQuote'],
                'permission_callback' => fn (WP_REST_Request $r) => $this->guard->authorize($r, ApiKeyAuth::SCOPE_QUOTE),
            ],
        ]);
        \register_rest_route(RestController::NAMESPACE_V1, '/quotes/(?P<id>qt_[0-9a-f]{32})', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getQuote'],
                'permission_callback' => fn (WP_REST_Request $r) => $this->guard->authorize($r, ApiKeyAuth::SCOPE_QUOTE),
            ],
        ]);
        \register_rest_route(RestController::NAMESPACE_V1, '/reservations', [
            [
                'methods' => 'POST',
                'callback' => [$this, 'createReservation'],
                'permission_callback' => fn (WP_REST_Request $r) => $this->guard->authorize($r, ApiKeyAuth::SCOPE_BOOK),
            ],
        ]);
        \register_rest_route(RestController::NAMESPACE_V1, '/reservations/(?P<reference>[A-Za-z0-9]{4,16})', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getReservation'],
                'permission_callback' => fn (WP_REST_Request $r) => $this->guard->authorize($r, ApiKeyAuth::SCOPE_READ),
            ],
        ]);
        \register_rest_route(RestController::NAMESPACE_V1, '/customer-fields', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'customerFields'],
                'permission_callback' => fn (WP_REST_Request $r) => $this->guard->authorize($r, ApiKeyAuth::SCOPE_READ),
            ],
        ]);
    }

    // ------------------------------------------------------------------
    // Handlers
    // ------------------------------------------------------------------

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function createQuote(WP_REST_Request $request)
    {
        return $this->guarded(function () use ($request) {
            $validator = $this->validator();
            $errors = $validator->validateKnownParams($request->get_params(), [
                'accommodation_id', 'check_in', 'check_out',
                'adults', 'children', 'options', 'coupon_code',
            ]);
            $errors = array_merge($errors, $validator->validateStay(
                [
                    'check_in' => $request->get_param('check_in'),
                    'check_out' => $request->get_param('check_out'),
                ],
                $request->get_param('adults'),
                $request->get_param('children')
            ));
            $errors = array_merge(
                $errors,
                $validator->validateAccommodationId($request->get_param('accommodation_id'))
            );
            $options = $request->get_param('options') ?? [];
            if (!is_array($options)) {
                $errors[] = RequestValidator::MALFORMED_OPTION;
            } else {
                $errors = array_merge($errors, $validator->validateOptions($options));
            }
            $rawCoupon = $request->get_param('coupon_code');
            if ($rawCoupon !== null && !is_string($rawCoupon)) {
                $errors[] = RequestValidator::INVALID_COUPON_CODE;
                $couponCode = '';
            } else {
                $couponCode = (string) ($rawCoupon ?? '');
                $errors = array_merge($errors, $validator->validateCouponCode($couponCode));
            }
            if ($errors) {
                return $this->validationError($errors);
            }

            $result = $this->service->createQuote($this->guard->clientId($request), [
                'accommodation_id' => (int) $request->get_param('accommodation_id'),
                'check_in' => (string) $request->get_param('check_in'),
                'check_out' => (string) $request->get_param('check_out'),
                'adults' => (int) $request->get_param('adults'),
                'children' => (int) $request->get_param('children'),
                'options' => array_values((array) $options),
                'coupon_code' => $couponCode,
            ]);
            return new WP_REST_Response($result, 201);
        });
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function getQuote(WP_REST_Request $request)
    {
        return $this->guarded(function () use ($request) {
            $result = $this->service->getQuote(
                $this->guard->clientId($request),
                (string) $request['id']
            );
            return new WP_REST_Response($result, 200);
        });
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function createReservation(WP_REST_Request $request)
    {
        return $this->guarded(function () use ($request) {
            $validator = $this->validator();
            $errors = $validator->validateKnownParams($request->get_params(), [
                'quote_id', 'idempotency_key', 'guest_approved', 'guest',
            ]);
            $errors = array_merge($errors, $validator->validateQuoteId($request->get_param('quote_id')));
            $errors = array_merge(
                $errors,
                $validator->validateIdempotencyKey($request->get_param('idempotency_key'))
            );
            $guest = $request->get_param('guest');
            if (!is_array($guest)) {
                $errors[] = GuestDetails::MALFORMED_GUEST;
            }
            if ($errors) {
                return $this->validationError($errors);
            }

            $result = $this->service->createReservation(
                $this->guard->clientId($request),
                (string) $request->get_param('idempotency_key'),
                (string) $request->get_param('quote_id'),
                $request->get_param('guest_approved') === true,
                $guest
            );
            return new WP_REST_Response($result['body'], $result['status']);
        });
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function getReservation(WP_REST_Request $request)
    {
        return $this->guarded(function () use ($request) {
            $token = (string) ($request->get_header('x-reservation-token') ?? '');
            $result = $this->service->getReservation((string) $request['reference'], $token);
            return new WP_REST_Response($result, 200);
        });
    }

    /**
     * Guest-details schema discovery: HBook's configured customer and
     * additional-booking-info form fields (Phase 2 scope decision).
     *
     * @return WP_REST_Response|WP_Error
     */
    public function customerFields(WP_REST_Request $request)
    {
        return $this->guarded(function () {
            return new WP_REST_Response([
                'customer_fields' => $this->fieldSchema($this->bridge->getCustomerFormFields()),
                'additional_info_fields' => $this->fieldSchema($this->bridge->getBookingInfoFormFields()),
                'notes' => [
                    'email_field' => 'email',
                    'region_fields' => ['usa_state_iso', 'canada_province_iso'],
                ],
            ], 200);
        });
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * @param list<array<string, mixed>> $fields
     * @return list<array<string, mixed>>
     */
    private function fieldSchema(array $fields): array
    {
        $schema = [];
        foreach ($fields as $field) {
            $choices = [];
            foreach ((array) ($field['choices'] ?? []) as $choice) {
                $choices[] = [
                    'id' => (int) ($choice['id'] ?? 0),
                    'name' => (string) ($choice['name'] ?? ''),
                ];
            }
            $schema[] = [
                'id' => (string) $field['id'],
                'type' => (string) ($field['type'] ?? 'text'),
                'name' => (string) ($field['name'] ?? ''),
                'required' => (string) ($field['required'] ?? 'no') === 'yes',
                'choices' => $choices,
            ];
        }
        return $schema;
    }

    private function validator(): RequestValidator
    {
        // Site-local "today" (matches how guests perceive dates), not UTC.
        return new RequestValidator((string) \current_time('Y-m-d'));
    }

    /**
     * @param callable(): (WP_REST_Response|WP_Error) $handler
     * @return WP_REST_Response|WP_Error
     */
    private function guarded(callable $handler)
    {
        try {
            return $handler();
        } catch (BookingException $error) {
            $payload = $error->payload();
            $details = array_values((array) ($payload['details'] ?? []));
            // The envelope carries code/message once; drop payload duplicates.
            unset($payload['details'], $payload['code'], $payload['message']);
            return new WP_Error($error->errorCode(), $error->getMessage(), array_merge(
                ['status' => $error->httpStatus(), 'details' => $details],
                $payload
            ));
        } catch (Throwable $error) {
            return new WP_Error('internal_error', 'Internal error.', [
                'status' => 500,
                'details' => [],
            ]);
        }
    }

    /**
     * @param list<string> $codes
     */
    private function validationError(array $codes): WP_Error
    {
        return new WP_Error('validation_failed', 'Request validation failed.', [
            'status' => 400,
            'details' => $codes,
        ]);
    }
}
