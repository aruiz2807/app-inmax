<?php

namespace Tests\Feature;

use App\Enums\MedicationMovementType;
use App\Livewire\Clerk\PurchasesPage;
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
            ->call('confirmPurchase')
            ->assertDispatched('close-purchase-details-modal');

        $this->assertSame(2, $scanned->fresh()->received_quantity);
        $this->assertSame(3, $manual->fresh()->received_quantity);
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
            'quantity' => 3,
        ]);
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
