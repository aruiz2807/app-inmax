<?php

namespace Tests\Feature;

use App\Enums\MedicationMovementType;
use App\Enums\MedicationPurchasesStatus;
use App\Livewire\Clerk\PurchasesPage;
use App\Livewire\Clerk\PurchasesTable;
use App\Livewire\Medications\MedicationsPage;
use App\Models\Medication;
use App\Models\MedicationMovement;
use App\Models\MedicationPurchase;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class PurchasesPageUploadInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private string $diskPath;

    protected function setUp(): void
    {
        parent::setUp();

        $disk = 'purchase-test-'.Str::uuid();
        Storage::set('local', Storage::fake($disk));
        $this->diskPath = Storage::disk('local')->path('');
        $this->actingAs(User::factory()->create());
    }

    protected function tearDown(): void
    {
        if (isset($this->diskPath)) {
            File::deleteDirectory($this->diskPath);
        }
        parent::tearDown();
    }

    public function test_it_saves_a_complete_invoice_and_its_files(): void
    {
        $supplier = Supplier::create(['name' => 'Proveedor']);

        $this->invoiceComponent($supplier, $this->invoiceXml())
            ->call('uploadInvoice')
            ->assertHasNoErrors()
            ->assertDispatched('close-upload-invoice-modal');

        $this->assertDatabaseHas('medication_purchases', [
            'supplier_id' => $supplier->id,
            'invoice' => 'F123',
            'status' => 'in_progress',
            'total' => 100,
        ]);
        $this->assertDatabaseCount('medication_purchase_details', 1);
        $this->assertDatabaseHas('medication_purchase_details', [
            'confirmed_quantity' => 0,
            'source' => 'purchase',
        ]);
        $this->assertDatabaseCount('medication_movements', 1);
        $purchaseId = \App\Models\MedicationPurchase::query()->sole()->id;
        Storage::disk('local')->assertExists("purchase-invoices/purchase-{$purchaseId}.pdf");
        Storage::disk('local')->assertExists("purchase-invoices/purchase-{$purchaseId}.xml");
    }

    public function test_it_rolls_back_an_invoice_without_valid_items(): void
    {
        $supplier = Supplier::create(['name' => 'Proveedor']);

        $this->invoiceComponent($supplier, '<Comprobante Folio="F123" Total="100"/>')
            ->call('uploadInvoice')
            ->assertDispatched('notify', type: 'error')
            ->assertNotDispatched('close-upload-invoice-modal');

        $this->assertDatabaseCount('medication_purchases', 0);
        $this->assertSame([], Storage::disk('local')->files('purchase-invoices'));
    }

    public function test_it_rolls_back_all_rows_and_files_when_a_movement_fails(): void
    {
        $supplier = Supplier::create(['name' => 'Proveedor']);
        $movements = 0;
        MedicationMovement::creating(function () use (&$movements) {
            if (++$movements === 2) {
                throw new \RuntimeException('Movement failed');
            }
        });

        try {
            $this->invoiceComponent($supplier, $this->invoiceXml(true))
                ->call('uploadInvoice')
                ->assertDispatched('notify', type: 'error');
        } finally {
            MedicationMovement::flushEventListeners();
        }

        $this->assertDatabaseCount('medication_purchases', 0);
        $this->assertDatabaseCount('medication_purchase_details', 0);
        $this->assertDatabaseCount('medication_movements', 0);
        $this->assertDatabaseCount('medications', 0);
        $this->assertSame([], Storage::disk('local')->files('purchase-invoices'));
    }

    public function test_it_rolls_back_when_storing_the_xml_fails(): void
    {
        $supplier = Supplier::create(['name' => 'Proveedor']);
        $component = $this->invoiceComponent($supplier, $this->invoiceXml());
        $disk = Storage::disk('local');
        $failingDisk = Mockery::mock($disk)->makePartial();
        $failingDisk->shouldReceive('put')->andReturnUsing(
            function ($path, $contents, $options = []) use ($disk) {
                if (str_starts_with($path, 'purchase-invoices/') && str_ends_with($path, '.xml')) {
                    return false;
                }

                return $disk->put($path, $contents, $options);
            }
        );
        Storage::set('local', $failingDisk);

        $component->call('uploadInvoice')->assertDispatched('notify', type: 'error');

        $this->assertDatabaseCount('medication_purchases', 0);
        $this->assertSame([], $disk->files('purchase-invoices'));
    }

    public function test_receipt_changes_are_discarded_until_the_purchase_is_confirmed(): void
    {
        $supplier = Supplier::create(['name' => 'Proveedor']);
        $component = $this->invoiceComponent($supplier, $this->invoiceXml(true))
            ->call('uploadInvoice');
        $purchase = MedicationPurchase::with('details.medication')->sole();
        $scanned = $purchase->details->firstWhere('medication.ean_code', '1111111111111');
        $manual = $purchase->details->firstWhere('medication.ean_code', '2222222222222');

        $component->call('showPurchaseDetails', $purchase->id)
            ->set('scannedEan', '1111111111111')
            ->call('processScan')
            ->set('scannedEan', '1111111111111')
            ->call('processScan')
            ->call('incrementQuantity', $manual->id)
            ->call('incrementQuantity', $manual->id)
            ->assertSet("adjustmentQuantities.{$scanned->id}", 2)
            ->assertSet("adjustmentQuantities.{$manual->id}", 2);

        $this->assertSame(1, $scanned->fresh()->received_quantity);
        $this->assertSame(1, $manual->fresh()->received_quantity);
        $this->assertDatabaseHas('medication_movements', [
            'medication_purchase_id' => $purchase->id,
            'medication_id' => $scanned->medication_id,
            'type' => MedicationMovementType::INPROGRESS->value,
            'quantity' => 1,
        ]);

        $component->call('resetPurchaseDetails')
            ->call('showPurchaseDetails', $purchase->id)
            ->assertSet("adjustmentQuantities.{$scanned->id}", 0)
            ->set('scannedEan', '1111111111111')
            ->call('processScan')
            ->set('scannedEan', '1111111111111')
            ->call('processScan')
            ->call('incrementQuantity', $manual->id)
            ->call('incrementQuantity', $manual->id)
            ->call('incrementQuantity', $manual->id)
            ->call('saveConfirmedQuantities')
            ->assertDispatched('open-purchase-summary-modal')
            ->assertSet('showReceiptSummary', true)
            ->assertDontSee('Medicamentos extra');

        $this->assertSame(1, $scanned->fresh()->received_quantity);
        $this->assertSame(2, $scanned->fresh()->confirmed_quantity);
        $this->assertSame(1, $manual->fresh()->received_quantity);
        $this->assertSame(3, $manual->fresh()->confirmed_quantity);
        $this->assertDatabaseHas('medication_movements', [
            'medication_purchase_id' => $purchase->id,
            'medication_id' => $scanned->medication_id,
            'type' => MedicationMovementType::INPROGRESS->value,
            'quantity' => 1,
        ]);

        $component->call('returnToPurchaseDetails')
            ->assertDispatched('open-purchase-details-modal')
            ->assertSet("adjustmentQuantities.{$scanned->id}", 2)
            ->assertSet("adjustmentQuantities.{$manual->id}", 3)
            ->call('saveConfirmedQuantities')
            ->set("returnExcess.{$manual->id}", true)
            ->call('confirmPurchase')
            ->assertDispatched('close-purchase-summary-modal');

        $this->assertSame(1, $scanned->fresh()->received_quantity);
        $this->assertSame(2, $scanned->fresh()->confirmed_quantity);
        $this->assertSame(1, $manual->fresh()->received_quantity);
        $this->assertSame(3, $manual->fresh()->confirmed_quantity);
        $this->assertDatabaseHas('medication_movements', [
            'medication_purchase_id' => $purchase->id,
            'medication_id' => $scanned->medication_id,
            'type' => MedicationMovementType::IN->value,
            'quantity' => 2,
        ]);
        $this->assertDatabaseHas('medication_movements', [
            'medication_purchase_id' => $purchase->id,
            'medication_id' => $manual->medication_id,
            'type' => MedicationMovementType::IN->value,
            'quantity' => 1,
        ]);
    }

    public function test_it_can_add_a_catalog_medication_missing_from_the_invoice(): void
    {
        $supplier = Supplier::create(['name' => 'Proveedor']);
        $component = $this->invoiceComponent($supplier, $this->invoiceXml())->call('uploadInvoice');
        $purchase = MedicationPurchase::with('details.medication')->sole();
        $medication = $purchase->details->first()->medication->replicate();
        $medication->ean_code = '0002222222222';
        $medication->name = 'Medicamento extra de prueba';
        $medication->save();

        $component->call('showPurchaseDetails', $purchase->id)
            ->set('scannedEan', '2222222222')
            ->call('processScan')
            ->assertSet('pendingExtraInCatalog', true)
            ->assertSee('no está en esta factura')
            ->assertDontSee('Tampoco se encuentra en el catálogo')
            ->call('addExtraMedication')
            ->assertSet('pendingExtraEan', null);

        $detail = $purchase->details()->where('medication_id', $medication->id)->sole();
        $this->assertSame('extra', $detail->source);
        $this->assertSame(0, $detail->received_quantity);
        $component->assertSet("adjustmentQuantities.{$detail->id}", 1);
        $this->assertDatabaseCount('medications', 2);
        $this->assertDatabaseHas('medication_movements', [
            'medication_purchase_id' => $purchase->id,
            'medication_id' => $medication->id,
            'type' => MedicationMovementType::INPROGRESS->value,
            'quantity' => 0,
        ]);

        $component->set('scannedEan', '0002222222222')
            ->call('processScan')
            ->assertSet('pendingExtraEan', null)
            ->assertSet("adjustmentQuantities.{$detail->id}", 2)
            ->call('saveConfirmedQuantities');

        $previousErrors = libxml_use_internal_errors(true);
        try {
            $document = new \DOMDocument();
            $document->loadHTML($component->html());
            $xpath = new \DOMXPath($document);
            $invoiceRows = $xpath->query("//table[caption[contains(., 'Medicamentos de la factura')]]/tbody/tr");
            $extraRows = $xpath->query("//table[caption[contains(., 'Medicamentos extra')]]/tbody/tr");

            $this->assertCount(1, $invoiceRows);
            $this->assertStringContainsString('Medicamento 1', $invoiceRows->item(0)->textContent);
            $this->assertCount(1, $extraRows);
            $this->assertStringContainsString('Medicamento extra de prueba', $extraRows->item(0)->textContent);
            $this->assertStringContainsString('bg-yellow-', $extraRows->item(0)->attributes->getNamedItem('class')->nodeValue);
            $this->assertStringContainsString('Devolver excedente', $extraRows->item(0)->textContent);
            $extraTotals = $xpath->query("//table[caption[contains(., 'Medicamentos extra')]]/tfoot/tr/td");
            $this->assertSame('0', trim($extraTotals->item(1)->textContent));
            $this->assertSame('2', trim($extraTotals->item(2)->textContent));
            $this->assertSame('2', trim($extraTotals->item(3)->textContent));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }

        $component->assertSee('Totales generales:')
            ->assertSee('Diferencia: 1')
            ->set("returnExcess.{$detail->id}", true)
            ->call('confirmPurchase');

        $this->assertSame(2, $detail->fresh()->confirmed_quantity);
        $this->assertDatabaseHas('medication_movements', [
            'medication_purchase_id' => $purchase->id,
            'medication_id' => $medication->id,
            'type' => MedicationMovementType::IN->value,
            'quantity' => 0,
        ]);
        $this->assertSame(2, $purchase->details()->count());
    }

    public function test_it_can_discard_or_add_a_medication_missing_from_the_catalog(): void
    {
        $supplier = Supplier::create(['name' => 'Proveedor']);
        $component = $this->invoiceComponent($supplier, $this->invoiceXml())->call('uploadInvoice');
        $purchase = MedicationPurchase::sole();

        $component->call('showPurchaseDetails', $purchase->id)
            ->set('scannedEan', '3333333333333')
            ->call('processScan')
            ->assertSet('pendingExtraInCatalog', false)
            ->assertSee('Tampoco se encuentra en el catálogo')
            ->call('saveConfirmedQuantities')
            ->assertSet('showReceiptSummary', false)
            ->call('discardExtraMedication')
            ->assertSet('pendingExtraEan', null);

        $this->assertDatabaseCount('medications', 1);
        $this->assertDatabaseCount('medication_purchase_details', 1);
        $this->assertDatabaseCount('medication_movements', 1);

        $component->set('scannedEan', '3333333333333')
            ->call('processScan')
            ->call('addExtraMedication');
        $medication = Medication::where('ean_code', '3333333333333')->sole();
        $detail = $purchase->details()->where('medication_id', $medication->id)->sole();

        $this->assertSame('Medicamento desconocido', $medication->name);
        $this->assertSame('extra', $detail->source);
        $component->assertSet("adjustmentQuantities.{$detail->id}", 1)
            ->call('saveConfirmedQuantities')
            ->call('confirmPurchase');

        $this->assertSame(1, $detail->fresh()->confirmed_quantity);
        $this->assertDatabaseHas('medication_movements', [
            'medication_purchase_id' => $purchase->id,
            'medication_id' => $medication->id,
            'type' => MedicationMovementType::IN->value,
            'quantity' => 1,
        ]);
    }

    public function test_cancellation_requires_a_reason_and_preserves_the_invoice_without_changing_stock(): void
    {
        $supplier = Supplier::create(['name' => 'Proveedor']);
        $component = $this->invoiceComponent($supplier, $this->invoiceXml())->call('uploadInvoice');
        $purchase = MedicationPurchase::with('details.medication')->sole();
        $medication = $purchase->details->first()->medication;
        $actions = new PurchasesTable();

        $this->assertContains('cancel', array_column($actions->actions($purchase), 'action'));
        $component->call('openCancelPurchase', $purchase->id)
            ->assertDispatched('open-cancel-purchase-modal')
            ->set('cancellationReason', '   ')
            ->call('cancelPurchase')
            ->assertHasErrors(['cancellationReason' => 'required']);

        $this->assertSame(MedicationPurchasesStatus::InProgress->value, $purchase->fresh()->status);
        $this->assertSame(0, $medication->existences);

        $component->set('cancellationReason', '  Error en la factura  ')
            ->call('cancelPurchase')
            ->assertHasNoErrors()
            ->assertDispatched('close-cancel-purchase-modal');

        $purchase->refresh();
        $this->assertSame(MedicationPurchasesStatus::Cancelled->value, $purchase->status);
        $this->assertSame('Error en la factura', $purchase->cancellation_reason);
        $this->assertSame(auth()->id(), $purchase->cancelled_by);
        $this->assertNotNull($purchase->cancelled_at);
        $this->assertSame(0, $medication->fresh()->existences);
        $this->assertDatabaseHas('medication_movements', [
            'medication_purchase_id' => $purchase->id,
            'medication_id' => $medication->id,
            'type' => MedicationMovementType::INPROGRESS->value,
        ]);
        $this->assertNotContains('cancel', array_column($actions->actions($purchase), 'action'));
        $this->assertContains('pdf', array_column($actions->actions($purchase), 'action'));
        $this->assertContains('xml', array_column($actions->actions($purchase), 'action'));
        $columns = array_column($actions->columns(), 'field');
        $this->assertNotContains('cancellation_reason', $columns);
        $this->assertNotContains('cancelled_by_name', $columns);
        $this->assertNotContains('cancelled_at_formatted', $columns);

        $component->call('downloadInvoice', $purchase->id)->assertFileDownloaded('F123.pdf');
        $component->call('downloadInvoiceXml', $purchase->id)->assertFileDownloaded('F123.xml');
        $component->call('showPurchaseDetails', $purchase->id)
            ->assertSee('Factura cancelada')
            ->assertSee('Error en la factura')
            ->assertSee(auth()->user()->name)
            ->assertSee($purchase->cancelled_at->format('d/m/Y H:i:s'))
            ->assertDontSee('Guardar y recibir')
            ->call('saveConfirmedQuantities')
            ->assertDispatched('notify', type: 'error');

        Livewire::test(MedicationsPage::class)
            ->call('openMovements', $medication->id)
            ->assertSee('Compra cancelada');
    }

    public function test_cancelled_purchases_cannot_be_received_even_if_a_summary_was_already_open(): void
    {
        $supplier = Supplier::create(['name' => 'Proveedor']);
        $receiver = $this->invoiceComponent($supplier, $this->invoiceXml())->call('uploadInvoice');
        $purchase = MedicationPurchase::with('details')->sole();
        $detail = $purchase->details->first();

        $receiver->call('showPurchaseDetails', $purchase->id)
            ->call('incrementQuantity', $detail->id)
            ->call('saveConfirmedQuantities')
            ->assertSet('showReceiptSummary', true);

        Livewire::test(PurchasesPage::class)
            ->call('openCancelPurchase', $purchase->id)
            ->set('cancellationReason', 'Pedido incorrecto')
            ->call('cancelPurchase');

        $receiver->call('confirmPurchase')->assertDispatched('notify', type: 'error');
        $this->assertSame(MedicationPurchasesStatus::Cancelled->value, $purchase->fresh()->status);
        $this->assertDatabaseMissing('medication_movements', [
            'medication_purchase_id' => $purchase->id,
            'type' => MedicationMovementType::IN->value,
        ]);
    }

    public function test_received_purchases_cannot_be_cancelled_even_with_a_stale_cancellation_modal(): void
    {
        $supplier = Supplier::create(['name' => 'Proveedor']);
        $receiver = $this->invoiceComponent($supplier, $this->invoiceXml())->call('uploadInvoice');
        $purchase = MedicationPurchase::with('details')->sole();
        $detail = $purchase->details->first();
        $canceller = Livewire::test(PurchasesPage::class)
            ->call('openCancelPurchase', $purchase->id)
            ->set('cancellationReason', 'Pedido incorrecto');

        $receiver->call('showPurchaseDetails', $purchase->id)
            ->call('incrementQuantity', $detail->id)
            ->call('saveConfirmedQuantities')
            ->call('confirmPurchase');

        $canceller->call('cancelPurchase')->assertDispatched('notify', type: 'error');
        $purchase->refresh();
        $this->assertSame(MedicationPurchasesStatus::Received->value, $purchase->status);
        $this->assertNull($purchase->cancellation_reason);
        $this->assertNotContains('cancel', array_column((new PurchasesTable())->actions($purchase), 'action'));
        $canceller->call('openCancelPurchase', $purchase->id)
            ->assertNotDispatched('open-cancel-purchase-modal')
            ->assertDispatched('notify', type: 'error');
    }

    private function invoiceComponent(Supplier $supplier, string $xml)
    {
        return Livewire::test(PurchasesPage::class)
            ->set('uploadSupplierId', $supplier->id)
            ->set('uploadInvoicePdfFile', UploadedFile::fake()->createWithContent('factura.pdf', '%PDF-1.4 test'))
            ->set('uploadInvoiceXmlFile', UploadedFile::fake()->createWithContent('factura.xml', $xml));
    }

    private function invoiceXml(bool $twoItems = false): string
    {
        $secondItem = $twoItems
            ? '<Concepto NoIdentificacion="2222222222222" Descripcion="Medicamento 2" Cantidad="1" Importe="50"/>'
            : '';

        return '<?xml version="1.0"?><Comprobante Folio="F123" SubTotal="100" Total="100"><Conceptos>'
            .'<Concepto NoIdentificacion="1111111111111" Descripcion="Medicamento 1" Cantidad="1" Importe="50"/>'
            .$secondItem.'</Conceptos></Comprobante>';
    }
}
