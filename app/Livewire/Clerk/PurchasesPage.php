<?php

namespace App\Livewire\Clerk;

use App\Enums\MedicationPurchasesStatus;
use App\Enums\MedicationMovementType;
use App\Models\Medication;
use App\Models\MedicationMovement;
use App\Models\MedicationPurchase;
use App\Models\MedicationPurchaseDetail;
use App\Models\Supplier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;
use Throwable;

class PurchasesPage extends Component
{
    use WithFileUploads;

    public ?int $uploadSupplierId = null;
    public $uploadInvoicePdfFile = null;
    public $uploadInvoiceXmlFile = null;
    public $selectedPurchase = null;
    public $adjustmentQuantities = [];
    public array $returnExcess = [];
    public bool $showReceiptSummary = false;
    public $scanningMode = false;
    public $scannedEan = '';
    public $lastScannedMedication = null;
    #[Locked]
    public ?string $pendingExtraEan = null;
    #[Locked]
    public bool $pendingExtraInCatalog = false;
    #[Locked]
    public ?int $cancellingPurchaseId = null;
    #[Locked]
    public ?string $cancellingInvoice = null;
    public string $cancellationReason = '';

    #[Layout('layouts.app')]
    public function render()
    {
        $suppliers = Supplier::query()
            ->orderBy('name')
            ->get(['id', 'name']);

        return view('livewire.clerk.purchases-page', [
            'suppliers' => $suppliers,
        ]);
    }

    public function uploadInvoice()
    {
        $validated = $this->validate([
            'uploadSupplierId' => ['required', 'exists:suppliers,id'],
            'uploadInvoicePdfFile' => ['required', 'file', 'mimes:pdf', 'max:5120'],
            'uploadInvoiceXmlFile' => ['required', 'file', 'mimes:xml', 'max:2048'],
        ], [
            'uploadSupplierId.required' => 'Seleccione un proveedor.',
            'uploadSupplierId.exists' => 'El proveedor seleccionado no es valido.',
            'uploadInvoicePdfFile.required' => 'Seleccione el archivo PDF.',
            'uploadInvoicePdfFile.mimes' => 'El archivo PDF debe ser un PDF valido.',
            'uploadInvoicePdfFile.max' => 'El PDF no debe superar 5MB.',
            'uploadInvoiceXmlFile.required' => 'Seleccione el archivo XML.',
            'uploadInvoiceXmlFile.mimes' => 'El archivo XML debe ser un XML valido.',
            'uploadInvoiceXmlFile.max' => 'El XML no debe superar 2MB.',
        ]);

        $storedPaths = [];
        try {
            $parsedSummary = DB::transaction(function () use ($validated, &$storedPaths) {
                $purchase = MedicationPurchase::create([
                    'supplier_id' => (int) $validated['uploadSupplierId'],
                    'invoice' => null,
                    'subtotal' => 0,
                    'total' => 0,
                    'status' => MedicationPurchasesStatus::Requested->value,
                ]);

                foreach (['pdf' => 'uploadInvoicePdfFile', 'xml' => 'uploadInvoiceXmlFile'] as $extension => $field) {
                    $path = "purchase-invoices/purchase-{$purchase->id}.{$extension}";
                    if (Storage::disk('local')->exists($path)) {
                        throw new \RuntimeException("Invoice file already exists: {$path}");
                    }

                    $storedPaths[] = $path;
                    $stream = $validated[$field]->readStream();
                    if (! is_resource($stream)) {
                        throw new \RuntimeException("Unable to read uploaded invoice file: {$path}");
                    }

                    try {
                        $stored = Storage::disk('local')->put($path, $stream);
                    } finally {
                        fclose($stream);
                    }

                    if (! $stored) {
                        throw new \RuntimeException("Unable to store invoice file: {$path}");
                    }
                }

                return $this->processInvoiceXml($purchase, $storedPaths[1]);
            });
            $parsedSummary['matched_items'] = $parsedSummary['matched_items'] - $parsedSummary['new_items'];
        } catch (Throwable $exception) {
            Log::error('PurchasesPage failed uploading invoice', [
                'paths' => $storedPaths,
                'exception' => $exception,
            ]);

            foreach ($storedPaths as $path) {
                try {
                    if (! Storage::disk('local')->delete($path)) {
                        Log::error('PurchasesPage failed deleting invoice file', ['path' => $path]);
                    }
                } catch (Throwable $cleanupException) {
                    Log::error('PurchasesPage failed deleting invoice file', [
                        'path' => $path,
                        'exception' => $cleanupException,
                    ]);
                }
            }

            $this->dispatch(
                'notify',
                type: 'error',
                content: 'No fue posible cargar la factura. Revise los archivos e intente nuevamente.',
                duration: 5000
            );

            return;
        }

        $this->dispatch(
            'notify',
            type: 'success',
            content: "Factura cargada. Detalles procesados: {$parsedSummary['matched_items']} encontrados, {$parsedSummary['new_items']} nuevos.",
            duration: 4000
        );

        $this->dispatch('close-upload-invoice-modal');
        $this->resetUploadForm();
        $this->dispatch('pg:eventRefresh-purchasesTable');
    }

    public function resetUploadForm()
    {
        $this->uploadSupplierId = null;
        $this->uploadInvoicePdfFile = null;
        $this->uploadInvoiceXmlFile = null;
        $this->resetValidation(['uploadSupplierId', 'uploadInvoicePdfFile', 'uploadInvoiceXmlFile']);
    }

    #[On('downloadPurchaseInvoicePdf')]
    public function downloadInvoice(int $purchaseId)
    {
        $purchase = MedicationPurchase::query()->findOrFail($purchaseId);

        $legacyPath = (string) $purchase->invoice;
        $currentPath = "purchase-invoices/purchase-{$purchase->id}.pdf";

        if (str_contains($legacyPath, '/') && Storage::disk('local')->exists($legacyPath)) {
            return Storage::disk('local')->download(
                $legacyPath,
                basename($legacyPath)
            );
        }

        if (Storage::disk('local')->exists($currentPath)) {
            $downloadName = ($purchase->invoice ?: ('compra-' . $purchase->id)) . '.pdf';

            return Storage::disk('local')->download(
                $currentPath,
                $downloadName
            );
        }

        if (blank($purchase->invoice)) {
            $this->dispatch(
                'notify',
                type: 'error',
                content: 'No se encontro la factura para esta compra.',
                duration: 4000
            );

            return null;
        }

        $this->dispatch(
            'notify',
            type: 'error',
            content: 'No se encontro el archivo PDF para esta compra.',
            duration: 4000
        );

        return null;
    }

    #[On('downloadPurchaseInvoiceXml')]
    public function downloadInvoiceXml(int $purchaseId)
    {
        $purchase = MedicationPurchase::query()->findOrFail($purchaseId);

        $xmlPath = "purchase-invoices/purchase-{$purchase->id}.xml";

        if (! Storage::disk('local')->exists($xmlPath)) {
            $this->dispatch(
                'notify',
                type: 'error',
                content: 'No se encontro el archivo XML para esta compra.',
                duration: 4000
            );

            return null;
        }

        $downloadName = ($purchase->invoice ?: ('compra-' . $purchase->id)) . '.xml';

        return Storage::disk('local')->download($xmlPath, $downloadName);
    }

    #[On('openCancelPurchase')]
    public function openCancelPurchase(int $purchaseId): void
    {
        $this->resetCancellation();
        $purchase = MedicationPurchase::query()->findOrFail($purchaseId);

        if ($purchase->status !== MedicationPurchasesStatus::InProgress->value) {
            $this->dispatch('notify', type: 'error', content: 'Solo se pueden cancelar facturas por recibir.', duration: 4000);
            return;
        }

        $this->cancellingPurchaseId = $purchase->id;
        $this->cancellingInvoice = $purchase->invoice ?: 'Compra #' . $purchase->id;
        $this->dispatch('open-cancel-purchase-modal');
    }

    public function resetCancellation(): void
    {
        $this->cancellingPurchaseId = null;
        $this->cancellingInvoice = null;
        $this->cancellationReason = '';
        $this->resetValidation('cancellationReason');
    }

    public function cancelPurchase(): void
    {
        if ($this->cancellingPurchaseId === null) {
            $this->dispatch('notify', type: 'error', content: 'Seleccione una factura para cancelar.', duration: 4000);
            return;
        }

        $this->cancellationReason = trim($this->cancellationReason);
        $validated = $this->validate([
            'cancellationReason' => ['required', 'string', 'max:2000'],
        ], [
            'cancellationReason.required' => 'Indique el motivo de la cancelación.',
            'cancellationReason.max' => 'El motivo no debe superar 2000 caracteres.',
        ]);

        $userId = auth()->id();
        if (!$userId) {
            throw new \RuntimeException('No authenticated user found for purchase cancellation.');
        }

        $cancelled = DB::transaction(function () use ($validated, $userId) {
            $purchase = MedicationPurchase::query()->lockForUpdate()->findOrFail($this->cancellingPurchaseId);
            if ($purchase->status !== MedicationPurchasesStatus::InProgress->value) {
                return false;
            }

            $purchase->update([
                'status' => MedicationPurchasesStatus::Cancelled->value,
                'cancellation_reason' => $validated['cancellationReason'],
                'cancelled_by' => $userId,
                'cancelled_at' => now(),
            ]);

            return true;
        });

        if (!$cancelled) {
            $this->dispatch('notify', type: 'error', content: 'La factura ya no está por recibir y no puede cancelarse.', duration: 4000);
            $this->dispatch('close-cancel-purchase-modal');
            $this->resetCancellation();
            $this->dispatch('pg:eventRefresh-purchasesTable');
            return;
        }

        $this->dispatch('notify', type: 'success', content: 'Factura cancelada.', duration: 4000);
        $this->dispatch('close-cancel-purchase-modal');
        $this->resetCancellation();
        $this->dispatch('pg:eventRefresh-purchasesTable');
    }

    #[On('showPurchaseDetails')]
    public function showPurchaseDetails(int $purchaseId)
    {
        $this->selectedPurchase = MedicationPurchase::query()
            ->with([
                'supplier:id,name',
                'cancelledBy:id,name',
                'details.medication:id,ean_code,name,trade_name',
            ])
            ->findOrFail($purchaseId);

        $this->adjustmentQuantities = [];
        $this->returnExcess = [];
        $this->pendingExtraEan = null;
        $this->pendingExtraInCatalog = false;
        foreach ($this->selectedPurchase->details as $detail) {
            $this->adjustmentQuantities[$detail->id] = $detail->confirmed_quantity;
            $this->returnExcess[$detail->id] = false;
        }

        $this->showReceiptSummary = false;
        $this->dispatch('open-purchase-details-modal');
        if ($this->selectedPurchase->status === MedicationPurchasesStatus::InProgress->value) {
            $this->enterScanningMode();
        } else {
            $this->exitScanningMode();
        }
    }

    public function resetPurchaseDetails()
    {
        $this->selectedPurchase = null;
        $this->adjustmentQuantities = [];
        $this->returnExcess = [];
        $this->showReceiptSummary = false;
        $this->scanningMode = false;
        $this->scannedEan = '';
        $this->lastScannedMedication = null;
        $this->pendingExtraEan = null;
        $this->pendingExtraInCatalog = false;
    }

    public function incrementQuantity(int $detailId)
    {
        if (isset($this->adjustmentQuantities[$detailId])) {
            $this->adjustmentQuantities[$detailId]++;
            $this->updateReceivedQuantity($detailId);
        }
    }

    public function decrementQuantity(int $detailId)
    {
        if (isset($this->adjustmentQuantities[$detailId]) && $this->adjustmentQuantities[$detailId] > 0) {
            $this->adjustmentQuantities[$detailId]--;
            $this->updateReceivedQuantity($detailId);
        }
    }

    public function updateReceivedQuantity(int $detailId)
    {
        $detail = MedicationPurchaseDetail::findOrFail($detailId);
        $newQuantity = (int) ($this->adjustmentQuantities[$detailId] ?? $detail->confirmed_quantity);

        // Validar que no sea negativo
        $newQuantity = max(0, $newQuantity);
        $this->adjustmentQuantities[$detailId] = $newQuantity;

        $this->selectedPurchase->refresh();
    }

    public function enterScanningMode()
    {
        $this->scanningMode = true;
        $this->scannedEan = '';
        $this->lastScannedMedication = null;

        $this->dispatch(
            'notify',
            type: 'info',
            content: 'Modo de escaneo activado.',
            duration: 3000
        );
    }

    public function exitScanningMode()
    {
        $this->scanningMode = false;
        $this->scannedEan = '';
        $this->lastScannedMedication = null;
    }

    public function processScan()
    {
        if (!$this->scannedEan || !$this->selectedPurchase || $this->pendingExtraEan !== null) {
            return;
        }

        $ean = $this->normalizeEan($this->scannedEan);

        if ($ean === '') {
            $this->dispatch(
                'notify',
                type: 'warning',
                content: 'Código EAN inválido.',
                duration: 2000
            );
            $this->scannedEan = '';
            return;
        }

        // Buscar el detalle que corresponde a este EAN
        $foundDetail = null;
        foreach ($this->selectedPurchase->details as $detail) {
            $detailEan = $this->normalizeEan((string) $detail->medication?->ean_code);
            if ($detailEan !== '' && ($detailEan === $ean || ltrim($detailEan, '0') === ltrim($ean, '0'))) {
                $foundDetail = $detail;
                break;
            }
        }

        if (!$foundDetail) {
            $this->pendingExtraEan = $ean;
            $this->pendingExtraInCatalog = $this->findMedicationByEan($ean, $this->buildMedicationEanIndex()) !== null;
            $this->scannedEan = '';
            return;
        }

        // Incrementar la cantidad
        if (!isset($this->adjustmentQuantities[$foundDetail->id])) {
            $this->adjustmentQuantities[$foundDetail->id] = $foundDetail->confirmed_quantity;
        }
        $this->adjustmentQuantities[$foundDetail->id]++;
        $newQuantity = $this->adjustmentQuantities[$foundDetail->id];

        // Mostrar el nombre del medicamento escaneado
        $medicationName = $foundDetail->medication?->name ?? 'Sin nombre';
        $this->lastScannedMedication = "{$medicationName} (Cantidad: {$newQuantity})";

        // Limpiar el input para el siguiente escaneo
        $this->scannedEan = '';

        // Disparar evento para limpiar el input en el frontend
        $this->dispatch('refresh-scan-input');
    }

    public function discardExtraMedication()
    {
        $this->pendingExtraEan = null;
        $this->pendingExtraInCatalog = false;
        $this->dispatch('refresh-scan-input');
    }

    public function addExtraMedication()
    {
        if (!$this->selectedPurchase || $this->pendingExtraEan === null) {
            return;
        }

        $userId = auth()->id();
        if (!$userId) {
            throw new \RuntimeException('No authenticated user found for medication movement creation.');
        }

        $ean = $this->pendingExtraEan;
        $detail = DB::transaction(function () use ($ean, $userId) {
            $purchase = MedicationPurchase::query()
                ->with('details.medication:id,ean_code')
                ->lockForUpdate()
                ->findOrFail($this->selectedPurchase->id);

            if ($purchase->status !== MedicationPurchasesStatus::InProgress->value) {
                return null;
            }

            foreach ($purchase->details as $existingDetail) {
                $detailEan = $this->normalizeEan((string) $existingDetail->medication?->ean_code);
                if ($detailEan !== '' && ($detailEan === $ean || ltrim($detailEan, '0') === ltrim($ean, '0'))) {
                    return $existingDetail;
                }
            }

            $medication = $this->findMedicationByEan($ean, $this->buildMedicationEanIndex());
            if (!$medication) {
                $medication = $this->createNewMedication([
                    'ean' => $ean,
                    'description' => 'Medicamento desconocido',
                    'quantity' => 1,
                    'importe' => 0,
                ]);
            }

            $detail = MedicationPurchaseDetail::create([
                'medication_purchase_id' => $purchase->id,
                'medication_id' => $medication->id,
                'requested_quantity' => 0,
                'received_quantity' => 0,
                'source' => 'extra',
                'price' => 0,
            ]);

            MedicationMovement::create([
                'medication_id' => $medication->id,
                'type' => MedicationMovementType::INPROGRESS->value,
                'adjustment' => false,
                'adjustment_comment' => null,
                'quantity' => 0,
                'reference' => 'Compra #' . $purchase->id . ' - Factura: ' . ($purchase->invoice ?: ('SIN-FOLIO-' . $purchase->id)),
                'prescription_id' => null,
                'medication_purchase_id' => $purchase->id,
                'user_id' => (int) $userId,
            ]);

            return $detail;
        });

        if (!$detail) {
            $this->dispatch('notify', type: 'error', content: 'Esta compra ya no está pendiente de recepción.', duration: 4000);
            return;
        }

        $this->selectedPurchase->refresh()->load([
            'supplier:id,name',
            'details.medication:id,ean_code,name,trade_name',
        ]);
        $this->adjustmentQuantities[$detail->id] = (int) ($this->adjustmentQuantities[$detail->id] ?? $detail->confirmed_quantity) + 1;
        $this->returnExcess[$detail->id] = $this->returnExcess[$detail->id] ?? false;
        $medicationName = $this->selectedPurchase->details->firstWhere('id', $detail->id)?->medication?->name;
        $this->lastScannedMedication = ($medicationName ?? 'Medicamento desconocido')
            . " (Cantidad: {$this->adjustmentQuantities[$detail->id]})";
        $this->discardExtraMedication();
    }

    public function saveConfirmedQuantities()
    {
        if (!$this->selectedPurchase) {
            return;
        }

        if ($this->pendingExtraEan !== null) {
            $this->dispatch('notify', type: 'warning', content: 'Añada o descarte el medicamento escaneado antes de continuar.', duration: 4000);
            return;
        }

        $purchase = DB::transaction(function () {
            $purchase = MedicationPurchase::query()
                ->with('details')
                ->lockForUpdate()
                ->findOrFail($this->selectedPurchase->id);
            if ($purchase->status !== MedicationPurchasesStatus::InProgress->value) {
                return null;
            }

            foreach ($purchase->details as $detail) {
                $quantity = max(0, (int) ($this->adjustmentQuantities[$detail->id] ?? 0));
                $detail->update(['confirmed_quantity' => $quantity]);
                $this->adjustmentQuantities[$detail->id] = $quantity;

                if ($quantity <= $detail->received_quantity) {
                    $this->returnExcess[$detail->id] = false;
                } else {
                    $this->returnExcess[$detail->id] = (bool) ($this->returnExcess[$detail->id] ?? false);
                }
            }

            return $purchase;
        });

        if (!$purchase) {
            $this->dispatch('notify', type: 'error', content: 'Esta compra ya no está pendiente de recepción.', duration: 4000);
            return;
        }

        $this->selectedPurchase = $purchase->fresh()->load([
            'supplier:id,name',
            'details.medication:id,ean_code,name,trade_name',
        ]);
        $this->scanningMode = false;
        $this->showReceiptSummary = true;

        $this->dispatch('close-purchase-details-modal');
        $this->dispatch('open-purchase-summary-modal');
    }

    public function returnToPurchaseDetails()
    {
        if (!$this->selectedPurchase || !$this->showReceiptSummary) {
            return;
        }

        $this->showReceiptSummary = false;
        $this->scanningMode = true;
        $this->scannedEan = '';
        $this->lastScannedMedication = null;
        $this->dispatch('close-purchase-summary-modal');
        $this->dispatch('open-purchase-details-modal');
    }

    public function confirmPurchase()
    {
        if (!$this->selectedPurchase || !$this->showReceiptSummary) {
            return;
        }

        $purchaseId = $this->selectedPurchase->id;

        $received = DB::transaction(function () use ($purchaseId) {
            $purchase = MedicationPurchase::query()
                ->with('details')
                ->lockForUpdate()
                ->findOrFail($purchaseId);

            if ($purchase->status !== MedicationPurchasesStatus::InProgress->value) {
                return false;
            }

            $purchase->update([
                'status' => MedicationPurchasesStatus::Received->value,
            ]);

            foreach ($purchase->details as $detail) {
                $confirmedQuantity = max(0, (int) $detail->confirmed_quantity);
                $receivedQuantity = max(0, (int) $detail->received_quantity);
                $returningExcess = $confirmedQuantity > $receivedQuantity
                    && (bool) ($this->returnExcess[$detail->id] ?? false);
                $inventoryQuantity = $returningExcess ? $receivedQuantity : $confirmedQuantity;

                $movement = MedicationMovement::query()
                    ->where('medication_purchase_id', $purchaseId)
                    ->where('medication_id', $detail->medication_id)
                    ->where('type', MedicationMovementType::INPROGRESS->value)
                    ->orderBy('id')
                    ->first();

                if (!$movement) {
                    throw new \RuntimeException("No pending inventory movement found for purchase detail {$detail->id}.");
                }

                $movement->update([
                    'type' => MedicationMovementType::IN->value,
                    'quantity' => $inventoryQuantity,
                ]);
            }

            return true;
        });

        if (!$received) {
            $this->dispatch('notify', type: 'error', content: 'Esta compra ya no está pendiente de recepción.', duration: 4000);
            return;
        }

        $this->dispatch(
            'notify',
            type: 'success',
            content: 'Compra confirmada como recibida.',
            duration: 4000
        );

        $this->dispatch('close-purchase-summary-modal');
        $this->resetPurchaseDetails();
        $this->dispatch('pg:eventRefresh-purchasesTable');
    }

    private function processInvoiceXml(MedicationPurchase $purchase, string $xmlPath)
    {
        $userId = auth()->id();

        if (! $userId) {
            throw new \RuntimeException('No authenticated user found for medication movement creation.');
        }

        $fullPath = Storage::disk('local')->path($xmlPath);
        $xmlContents = file_get_contents($fullPath);

        if ($xmlContents === false) {
            throw new \RuntimeException('Unable to read XML contents.');
        }

        $xml = simplexml_load_string($xmlContents);

        if ($xml === false) {
            throw new \RuntimeException('Unable to parse XML document.');
        }

        $parsedInvoice = $this->extractInvoiceDataFromXml($xml);
        if ($parsedInvoice['items'] === []) {
            throw new \RuntimeException('The invoice XML contains no valid medication items.');
        }

        $medicationsByEan = $this->buildMedicationEanIndex();

        /*Log::info('PurchasesPage XML parse summary', [
            'purchase_id' => $purchase->id,
            'folio' => $parsedInvoice['folio'] ?? null,
            'subtotal' => $parsedInvoice['subtotal'] ?? null,
            'total' => $parsedInvoice['total'] ?? null,
            'parsed_items_count' => count($parsedInvoice['items'] ?? []),
            'ean_index_count' => count($medicationsByEan),
        ]);*/

        foreach (($parsedInvoice['items'] ?? []) as $idx => $parsedItem) {
            /*Log::info('PurchasesPage parsed XML item', [
                'purchase_id' => $purchase->id,
                'row' => $idx + 1,
                'ean' => $parsedItem['ean'] ?? null,
                'quantity' => $parsedItem['quantity'] ?? null,
                'importe' => $parsedItem['importe'] ?? null,
                'raw_chunk' => $parsedItem['raw_chunk'] ?? null,
            ]);*/
        }

        $matchedItems = 0;
        $newItems = 0;

        DB::transaction(function () use ($purchase, $parsedInvoice, &$medicationsByEan, &$matchedItems, &$newItems, $userId) {
            foreach ($parsedInvoice['items'] as $item) {
                $medication = $this->findMedicationByEan((string) $item['ean'], $medicationsByEan);

                if (! $medication) {
                    Log::warning('PurchasesPage medication not found by EAN (XML)', [
                        'purchase_id' => $purchase->id,
                        'ean' => $item['ean'] ?? null,
                        'normalized_ean' => $this->normalizeEan((string) ($item['ean'] ?? '')),
                        'quantity' => $item['quantity'] ?? null,
                        'importe' => $item['importe'] ?? null,
                        'raw_chunk' => $item['raw_chunk'] ?? null,
                    ]);

                    // TODO: aqui se agregara la logica alternativa para medicamentos no registrados.
                    $this->createNewMedication($item);

                    $medicationsByEan = $this->buildMedicationEanIndex();
                    $medication = $this->findMedicationByEan((string) $item['ean'], $medicationsByEan);

                    $newItems++;
                    // continue;
                }

                /*Log::info('PurchasesPage medication matched by EAN (XML)', [
                    'purchase_id' => $purchase->id,
                    'ean' => $item['ean'] ?? null,
                    'normalized_ean' => $this->normalizeEan((string) ($item['ean'] ?? '')),
                    'medication_id' => $medication->id,
                    'medication_ean_code' => $medication->ean_code,
                    'quantity' => $item['quantity'] ?? null,
                    'importe' => $item['importe'] ?? null,
                ]);*/

                try {
                    $quantity = (int) $item['quantity'];
                    $price = (float) $item['importe'];

                    MedicationPurchaseDetail::create([
                        'medication_purchase_id' => $purchase->id,
                        'medication_id' => $medication->id,
                        'requested_quantity' => $quantity,
                        'received_quantity' => $quantity,
                        'price' => $price,
                    ]);

                    MedicationMovement::create([
                        'medication_id' => $medication->id,
                        'type' => MedicationMovementType::INPROGRESS->value,
                        'adjustment' => false,
                        'adjustment_comment' => null,
                        'quantity' => $quantity,
                        'reference' => 'Compra #' . $purchase->id . ' - Factura: ' . ($parsedInvoice['folio'] ?: ('SIN-FOLIO-' . $purchase->id)),
                        'prescription_id' => null,
                        'medication_purchase_id' => $purchase->id,
                        'user_id' => (int) $userId,
                    ]);

                    $matchedItems++;
                } catch (Throwable $rowException) {
                    Log::error('PurchasesPage failed persisting parsed XML row', [
                        'purchase_id' => $purchase->id,
                        'ean' => $item['ean'] ?? null,
                        'normalized_ean' => $this->normalizeEan((string) ($item['ean'] ?? '')),
                        'medication_id' => $medication->id,
                        'quantity' => $item['quantity'] ?? null,
                        'importe' => $item['importe'] ?? null,
                        'message' => $rowException->getMessage(),
                        'line' => $rowException->getLine(),
                        'file' => $rowException->getFile(),
                    ]);

                    throw $rowException;
                }
            }

            $status = MedicationPurchasesStatus::InProgress->value;

            $purchase->update([
                'invoice' => $parsedInvoice['folio'] ?: ('SIN-FOLIO-' . $purchase->id),
                'subtotal' => (float) $parsedInvoice['subtotal'],
                'total' => (float) $parsedInvoice['total'],
                'status' => $status,
            ]);
        });

        return [
            'matched_items' => $matchedItems,
            'new_items' => $newItems,
            'subtotal' => (float) $parsedInvoice['subtotal'],
            'total' => (float) $parsedInvoice['total'],
        ];
    }

    private function extractInvoiceDataFromXml(\SimpleXMLElement $xml)
    {
        $attributes = $xml->attributes();

        $folio = trim((string) ($attributes['Folio'] ?? ''));
        $subtotal = $this->toFloatNumber((string) ($attributes['SubTotal'] ?? '0'));
        $total = $this->toFloatNumber((string) ($attributes['Total'] ?? '0'));

        $items = $this->extractInvoiceItemsFromXml($xml);

        return [
            'folio' => $folio !== '' ? $folio : null,
            'subtotal' => $subtotal,
            'total' => $total,
            'items' => $items,
        ];
    }

    private function extractInvoiceItemsFromXml(\SimpleXMLElement $xml)
    {
        $items = [];
        $seen = [];

        $namespaces = $xml->getDocNamespaces(true);
        if (isset($namespaces['cfdi'])) {
            $xml->registerXPathNamespace('cfdi', $namespaces['cfdi']);
            $concepts = $xml->xpath('//cfdi:Concepto') ?: [];
        } else {
            $concepts = $xml->xpath('//Concepto') ?: [];
        }

        foreach ($concepts as $concept) {
            $attributes = $concept->attributes();

            $rawIdentifier = (string) ($attributes['NoIdentificacion'] ?? '');
            $description = (string) ($attributes['Descripcion'] ?? '');

            $ean = $this->normalizeEan($rawIdentifier);
            if ($ean === '' && preg_match('/\b(\d{13})\b/', $description, $eanMatch)) {
                $ean = $eanMatch[1];
            }

            $quantity = (int) round($this->toFloatNumber((string) ($attributes['Cantidad'] ?? '0')));
            $importe = $this->toFloatNumber((string) ($attributes['Importe'] ?? '0'));

            if ($ean === '' || $quantity <= 0 || $importe <= 0) {
                continue;
            }

            $item = [
                'ean' => $ean,
                'description' => $description,
                'quantity' => $quantity,
                'importe' => $importe,
                'raw_chunk' => trim($rawIdentifier . ' ' . $description),
            ];

            $key = implode('|', [
                $item['ean'],
                $item['description'],
                (string) $item['quantity'],
                number_format((float) $item['importe'], 2, '.', ''),
            ]);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $items[] = $item;
        }

        return $items;
    }

    private function createNewMedication(array $item)
    {
        return Medication::create([
            'code' => '',
            'ean_code' => $this->normalizeEan((string) ($item['ean'] ?? '')),
            'name' => $item['description'] ?? 'Medicamento desconocido',
            'trade_name' => '',
            'active_substance' => '',
            'lab' => '',
            'packaging' => '',
            'price_public' => round($item['importe'] / ($item['quantity'] ?? 1), 2),
            'price_members' => 0.0,
            'status' => 'Active',
        ]);
    }

    private function buildMedicationEanIndex()
    {
        $index = [];

        $medications = Medication::query()
            ->whereNotNull('ean_code')
            ->get(['id', 'ean_code']);

        foreach ($medications as $medication) {
            $normalized = $this->normalizeEan((string) $medication->ean_code);

            if ($normalized === '') {
                continue;
            }

            if (! isset($index[$normalized])) {
                $index[$normalized] = $medication;
            }

            $withoutLeadingZeros = ltrim($normalized, '0');
            if ($withoutLeadingZeros !== '' && ! isset($index[$withoutLeadingZeros])) {
                $index[$withoutLeadingZeros] = $medication;
            }
        }

        return $index;
    }

    private function findMedicationByEan(string $ean, array $medicationsByEan)
    {
        $normalized = $this->normalizeEan($ean);

        if ($normalized === '') {
            return null;
        }

        if (isset($medicationsByEan[$normalized])) {
            return $medicationsByEan[$normalized];
        }

        $withoutLeadingZeros = ltrim($normalized, '0');

        if ($withoutLeadingZeros !== '' && isset($medicationsByEan[$withoutLeadingZeros])) {
            return $medicationsByEan[$withoutLeadingZeros];
        }

        return null;
    }

    private function normalizeEan(string $ean)
    {
        return preg_replace('/\D+/', '', trim($ean)) ?? '';
    }

    private function toFloatNumber(string $value)
    {
        $clean = str_replace(['$', ' '], '', trim($value));

        if (str_contains($clean, ',') && str_contains($clean, '.')) {
            $lastComma = strrpos($clean, ',');
            $lastDot = strrpos($clean, '.');

            if ($lastComma > $lastDot) {
                $clean = str_replace('.', '', $clean);
                $clean = str_replace(',', '.', $clean);
            } else {
                $clean = str_replace(',', '', $clean);
            }
        } elseif (str_contains($clean, ',')) {
            $clean = str_replace(',', '.', $clean);
        }

        return is_numeric($clean) ? (float) $clean : 0.0;
    }
}
