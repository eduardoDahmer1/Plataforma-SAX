<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'status',
        'total',
        'discount',
        'cupon_id',
        'payment_method',
        'payment_currency',
        'payment_amount',
        'payment_exchange_rate',
        'payment_card_country',
        'deposit_receipt',
        'name',
        'birth_date',
        'document',
        'document_type',
        'email',
        'phone_country',
        'phone',
        'address',
        'city',
        'state',
        'country',
        'cep',
        'street',
        'number',
        'observations',
        'shipping',
        'store',

        // Novos campos compatíveis com a outra plataforma
        'order_number',
        'txnid',
        'charge_id',
        'pay_id',
        'payment_status',
        'payment_response_code',
        'payment_response_message',
        'payment_failed_at',
        'read_at',
        'refund_request_status',
        'refund_request_reason',
        'refund_request_details',
        'refund_requested_at',
        'refund_request_resolved_at',
        'refund_request_resolved_by',

        'shipping_cost',
        'shipping_provider',
        'shipping_service_code',
        'shipping_service_name',
        'shipping_currency',
        'shipping_provider_cost',
        'shipping_markup_percent',
        'shipping_billable_weight_kg',
        'shipping_package_count',
        'shipping_packages',
        'shipping_estimated_delivery_at',
        'shipping_quote_reference',
        'dhl_tracking_number',
        'dhl_dispatch_confirmation_number',
        'dhl_tracking_url',
        'dhl_odd_url',
        'dhl_shipment_status',
        'dhl_shipment_environment',
        'dhl_planned_shipping_at',
        'dhl_shipment_created_at',
        'dhl_last_tracking_at',
        'dhl_tracking_events',
        'dhl_documents',
        'dhl_warnings',
        'packing_cost',
        'tax',

        'currency_sign',
        'currency_value',
        'locale',
        'terms_accepted_at',
        'terms_version',
        'rendix_terms_accepted_at',

        'shipping_name',
        'shipping_email',
        'shipping_phone',
        'shipping_country',
        'complement', // Adicionar este
        'district',   // Adicionar este
        'shipping_state',
        'shipping_city',
        'shipping_zip',
        'shipping_address',
        'shipping_address_number',
        'shipping_complement',
        'shipping_district',
        'shipping_document',

        'order_note',
        'internal_note',

        'affilate_user',
        'affilate_charge',

        'location',
        'delivery_method',
        'description',
        'payment',
        'payment_currency',
        'payment_amount',
        'payment_exchange_rate',
        'payment_card_country',
    ];

    protected $casts = [
        'birth_date' => 'date',
        'payment_failed_at' => 'datetime',
        'read_at' => 'datetime',
        'refund_requested_at' => 'datetime',
        'refund_request_resolved_at' => 'datetime',
        'terms_accepted_at' => 'datetime',
        'rendix_terms_accepted_at' => 'datetime',
        'shipping_packages' => 'array',
        'shipping_provider_cost' => 'float',
        'shipping_estimated_delivery_at' => 'datetime',
        'dhl_planned_shipping_at' => 'datetime',
        'dhl_shipment_created_at' => 'datetime',
        'dhl_last_tracking_at' => 'datetime',
        'dhl_tracking_events' => 'array',
        'dhl_documents' => 'array',
        'dhl_warnings' => 'array',
    ];

    public function depositReceiptPath(): ?string
    {
        if (blank($this->deposit_receipt)) {
            return null;
        }

        return str_starts_with($this->deposit_receipt, 'deposits/')
            ? $this->deposit_receipt
            : 'deposits/'.$this->deposit_receipt;
    }

    // Relacionamento com itens do pedido
    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }

    // Relacionamento com o usuário
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // Relacionamento com o cupom
    public function cupon()
    {
        return $this->belongsTo(Cupon::class);
    }

    public function receipt()
    {
        return $this->hasOne(Receipt::class);
    }

    public function paymentTransactions()
    {
        return $this->hasMany(PaymentTransaction::class);
    }

    public function paymentProofs()
    {
        return $this->hasMany(OrderPaymentProof::class)->latest();
    }

    public function stockReservations()
    {
        return $this->hasMany(CheckoutStockReservation::class);
    }

    public function orderNotes()
    {
        return $this->hasMany(OrderNote::class)->latest();
    }

    public function isPaid(): bool
    {
        return $this->status === 'paid' || $this->payment_status === 'paid';
    }

    public function hasDhlShipment(): bool
    {
        return filled($this->dhl_tracking_number);
    }
}
