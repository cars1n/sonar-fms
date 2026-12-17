<?php

namespace Tests\Feature;

use App\Models\PaymentMethod;
use App\PaymentMethods\Cash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PaymentMethodTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->signIn();
    }

    public function test_payment_method_permissions_are_working()
    {
        $this->get(route('payment-methods.index'))
            ->assertForbidden();
    }

    public function test_can_access_payment_method_index_page()
    {
        $this->assignPermission('view', PaymentMethod::class);

        $this->get(route('payment-methods.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('title')
                ->has('breadcrumbs')
                ->has('paymentMethods', count(PaymentMethod::drivers()))
                ->where('paymentMethods.0.key', 'bank_transfer')
                ->where('paymentMethods.0.payment_method.id', null)
                ->where('canCreate', false)
                ->where('canUpdate', false)
                ->component('payment-methods/Index')
            );
    }

    public function test_first_method_can_be_set_up_and_edited_without_exposing_unconfigured_methods_to_payments(): void
    {
        foreach (['view', 'create', 'update'] as $permission) {
            $this->assignPermission($permission, PaymentMethod::class);
        }
        $this->getJson('/payment-methods/all')->assertOk()->assertExactJson([]);
        $this->get(route('payment-methods.create', ['driver' => 'bank_transfer']))
            ->assertInertia(fn (Assert $page) => $page->where('driver', 'bank_transfer'));

        $data = ['driver' => 'bank_transfer', 'active' => true, 'show_on_invoice' => false, 'options' => []];
        $this->post(route('payment-methods.store'), $data)->assertRedirect(route('payment-methods.index'));
        $method = $this->school->paymentMethods()->sole();
        $this->get(route('payment-methods.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('canCreate', true)
                ->where('canUpdate', true)
                ->where('paymentMethods.0.payment_method.id', $method->id)
                ->where('paymentMethods.1.payment_method.id', null)
            );
        $this->getJson('/payment-methods/all')->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.payment_method.id', $method->id);
        $this->put(route('payment-methods.update', $method), ['active' => false] + $data)
            ->assertRedirect(route('payment-methods.index'));
        $this->assertFalse($method->fresh()->active);
    }

    public function test_can_access_create_page()
    {
        $this->assignPermission('create', PaymentMethod::class);

        $this->get(route('payment-methods.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('title')
                ->has('breadcrumbs')
                ->has('drivers')
                ->component('payment-methods/Create')
            );
    }

    public function test_can_create_new_cash_payment_method()
    {
        $this->assignPermission('create', PaymentMethod::class);

        $data = [
            'driver' => 'cash',
            'active' => false,
            'show_on_invoice' => false,
            'invoice_description' => 'My description',
            'options' => [
                'instructions' => 'These are my instructions',
            ],
        ];

        $this->post(route('payment-methods.store'), $data)
            ->assertRedirect()
            ->assertSessionHas('success');

        /** @var PaymentMethod $method */
        $method = $this->school->paymentMethods()->first();
        $this->assertFalse($method->active);
        $this->assertFalse($method->show_on_invoice);
        $this->assertEquals('cash', $method->driver);
        $this->assertInstanceOf(Cash::class, $method->getDriver());
    }

    public function test_cannot_create_duplicate_payment_method_driver()
    {
        $this->assignPermission('create', PaymentMethod::class);

        PaymentMethod::factory()->create(['driver' => 'cash']);

        $data = [
            'driver' => 'cash',
            'active' => false,
            'show_on_invoice' => false,
            'invoice_description' => 'My description',
            'options' => [
                'instructions' => 'These are my instructions',
            ],
        ];

        $this->post(route('payment-methods.store'), $data)
            ->assertSessionHasErrors('driver');
    }

    public function test_can_show_edit_page()
    {
        $this->assignPermission('update', PaymentMethod::class);

        /** @var PaymentMethod $method */
        $method = PaymentMethod::factory()->create(['driver' => 'cash']);

        $this->get(route('payment-methods.edit', $method))
            ->assertInertia(fn (Assert $page) => $page
                ->has('title')
                ->has('breadcrumbs')
                ->has('paymentMethod')
                ->has('drivers')
            );
    }

    public function test_update_existing_payment_method()
    {
        $this->withoutExceptionHandling();
        $this->assignPermission('update', PaymentMethod::class);

        /** @var PaymentMethod $method */
        $method = PaymentMethod::factory()->create(['driver' => 'cash']);

        $data = [
            'driver' => 'cash',
            'active' => false,
            'show_on_invoice' => false,
            'invoice_description' => 'My description',
            'options' => [
                'instructions' => 'These are my instructions',
            ],
        ];

        $this->put(route('payment-methods.update', $method), $data)
            ->assertSessionHas('success')
            ->assertRedirect(route('payment-methods.index'));

        $method->refresh();

        $this->assertFalse($method->active);
        $this->assertFalse($method->show_on_invoice);
        $this->assertEquals($data['invoice_description'], $method->invoice_description);
        $this->assertEquals($data['options'], $method->options);
    }
}
