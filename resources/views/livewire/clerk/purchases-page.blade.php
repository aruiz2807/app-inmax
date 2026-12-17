<div>
    <x-slot name="header">
        {{ __('app.purchases') }}
    </x-slot>

    <x-ui.card size="full">
        <x-ui.heading class="flex items-center justify-between mb-4" level="h3" size="sm">
            <span>Historial de compras</span>

            <x-ui.modal.trigger id="upload-invoice-modal" wire:click="resetUploadForm">
                <x-ui.button type="button" icon="arrow-up-tray" color="teal">
                        Cargar factura
                </x-ui.button>
            </x-ui.modal.trigger>
        </x-ui.heading>

        <p class="mb-4">Consulte las compras de medicamentos registradas en el sistema</p>
    </x-ui.card>

    <div class="pt-2">
        <x-ui.card size="full">
            <livewire:clerk.purchases-table />
        </x-ui.card>
    </div>

    <x-ui.modal
        id="upload-invoice-modal"
        animation="fade"
        width="2xl"
        heading="Cargar factura"
        description="Seleccione el proveedor y cargue ambos archivos de respaldo (PDF y XML)"
        x-on:open-upload-invoice-modal.window="$data.open()"
        x-on:close-upload-invoice-modal.window="$data.close()"
    >
        <form wire:submit="uploadInvoice">
            <x-ui.fieldset label="Informacion de la factura">
                <x-ui.field required>
                    <x-ui.label>Proveedor</x-ui.label>
                    <x-ui.select wire:model.live="uploadSupplierId" placeholder="Seleccione un proveedor">
                        @foreach($suppliers as $supplier)
                            <x-ui.select.option value="{{ $supplier->id }}">
                                {{ $supplier->name }}
                            </x-ui.select.option>
                        @endforeach
                    </x-ui.select>
                    <x-ui.error name="uploadSupplierId" />
                </x-ui.field>

                <x-ui.field required>
                    <x-ui.label>Archivo PDF</x-ui.label>
                    <input
                        type="file"
                        wire:model="uploadInvoicePdfFile"
                        accept="application/pdf"
                        class="block w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-md file:border-0 file:text-sm file:font-medium file:bg-gray-100 file:text-gray-700 hover:file:bg-gray-200"
                    />
                    <x-ui.error name="uploadInvoicePdfFile" />
                    <div wire:loading wire:target="uploadInvoicePdfFile" class="text-sm text-neutral-500 mt-2">
                        Subiendo archivo...
                    </div>
                </x-ui.field>

                <x-ui.field required>
                    <x-ui.label>Archivo XML</x-ui.label>
                    <input
                        type="file"
                        wire:model="uploadInvoiceXmlFile"
                        accept="text/xml,application/xml,.xml"
                        class="block w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-md file:border-0 file:text-sm file:font-medium file:bg-gray-100 file:text-gray-700 hover:file:bg-gray-200"
                    />
                    <x-ui.error name="uploadInvoiceXmlFile" />
                    <div wire:loading wire:target="uploadInvoiceXmlFile" class="text-sm text-neutral-500 mt-2">
                        Subiendo archivo...
                    </div>
                </x-ui.field>
            </x-ui.fieldset>

            <div class="w-full flex justify-end gap-3 pt-4">
                <x-ui.button type="button" x-on:click="$data.close();" icon="x-mark" variant="outline">
                    Cancelar
                </x-ui.button>

                <x-ui.button type="submit" icon="check" variant="primary" color="teal">
                    Guardar factura
                </x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal
        id="cancel-purchase-modal"
        animation="fade"
        width="2xl"
        heading="Cancelar factura"
        description="Indique el motivo y confirme la cancelación. Esta acción impide recibir la factura."
        x-on:open-cancel-purchase-modal.window="$data.open()"
        x-on:close-cancel-purchase-modal.window="$data.close()"
    >
        @if($cancellingPurchaseId !== null)
            <form wire:submit="cancelPurchase" class="space-y-4">
                <p>Se cancelará la factura <strong>{{ $cancellingInvoice }}</strong>.</p>
                <x-ui.field required>
                    <x-ui.label>Motivo de cancelación</x-ui.label>
                    <x-ui.textarea wire:model="cancellationReason" rows="4" maxlength="2000" required />
                    <x-ui.error name="cancellationReason" />
                </x-ui.field>
                <div class="flex justify-end gap-3">
                    <x-ui.button type="button" x-on:click="$wire.resetCancellation(); $data.close()" variant="outline">
                        Volver
                    </x-ui.button>
                    <x-ui.button type="submit" color="red" wire:loading.attr="disabled" wire:target="cancelPurchase">
                        Confirmar cancelación
                    </x-ui.button>
                </div>
            </form>
        @endif
    </x-ui.modal>

    <x-ui.modal
        id="purchase-details-modal"
        animation="fade"
        width="5xl"
        heading="Detalle de factura"
        description="Revise la informacion general y los medicamentos incluidos en la compra"
        x-on:open-purchase-details-modal.window="$data.open()"
        x-on:close-purchase-details-modal.window="$data.close(true, true)"
        x-on:modal-closing="if (Object.values($wire.adjustmentQuantities).some(quantity => quantity !== '' && Number(quantity) !== 0) && !confirm('¿Seguro de salir? Se perderán los cambios.')) $event.preventDefault()"
    >
        @if($selectedPurchase)
            <div class="space-y-4">
                @if ($selectedPurchase->status === 'cancelled')
                    <div class="rounded-lg border border-red-200 bg-red-50 p-4 text-red-900">
                        <p class="font-semibold">Factura cancelada</p>
                        <p>Motivo: {{ $selectedPurchase->cancellation_reason }}</p>
                        <p>Cancelada por: {{ $selectedPurchase->cancelledBy?->name ?? '-' }}</p>
                        <p>Fecha: {{ $selectedPurchase->cancelled_at?->format('d/m/Y H:i:s') ?? '-' }}</p>
                    </div>
                @endif
                @if ($selectedPurchase->status === 'in_progress')
                    <div
                        class="flex gap-2"
                        x-data="{ eanValue: @entangle('scannedEan').live }"
                        @refresh-scan-input.window="eanValue = ''; $nextTick(() => $root.querySelector('input')?.focus())"
                    >
                        @if ($scanningMode)
                            <x-ui.button
                                type="button"
                                wire:click="exitScanningMode"
                                icon="x-mark"
                                variant="outline"
                                color="red"
                            >
                                Cancelar escaneo
                            </x-ui.button>

                            <div
                                wire:key="scan-input"
                                class="flex-1"
                                x-intersect="setTimeout(() => $el.querySelector('input')?.focus(), 200)"
                            >
                                <x-ui.input
                                    type="text"
                                    x-model="eanValue"
                                    wire:keydown.enter="processScan"
                                    placeholder="Escanear código EAN..."
                                    data-scan-input
                                    :disabled="$pendingExtraEan !== null"
                                />
                            </div>
                        @else
                            <x-ui.button
                                type="button"
                                wire:click="enterScanningMode"
                                variant="primary"
                                color="teal"
                            >
                                Escanear
                            </x-ui.button>
                        @endif
                    </div>

                    @if ($pendingExtraEan !== null)
                        <div role="alert" class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-amber-900">
                            <p>El medicamento con EAN {{ $pendingExtraEan }} no está en esta factura.</p>
                            @if (!$pendingExtraInCatalog)
                                <p>Tampoco se encuentra en el catálogo. Se añadirá como «Medicamento desconocido».</p>
                            @endif
                            <p class="mt-1">¿Desea añadirlo o descartarlo?</p>
                            <div class="mt-3 flex gap-2">
                                <x-ui.button type="button" wire:click="discardExtraMedication" variant="outline">
                                    Descartar
                                </x-ui.button>
                                <x-ui.button type="button" wire:click="addExtraMedication" variant="primary" color="teal">
                                    Añadir
                                </x-ui.button>
                            </div>
                        </div>
                    @endif

                    @if ($lastScannedMedication && $pendingExtraEan === null)
                        <div class="bg-green-50 border border-green-200 rounded-lg p-3">
                            <p class="text-sm text-green-800">
                                <strong>✓ Escaneado:</strong> {{ $lastScannedMedication }}
                            </p>
                        </div>
                    @endif
                @endif

                <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
                    <div>
                        <x-ui.label>Folio</x-ui.label>
                        <x-ui.text class="font-semibold">{{ $selectedPurchase->invoice ?: '-' }}</x-ui.text>
                    </div>

                    <div>
                        <x-ui.label>Proveedor</x-ui.label>
                        <x-ui.text class="font-semibold">{{ $selectedPurchase->supplier?->name ?? 'Sin proveedor' }}</x-ui.text>
                    </div>

                    <div>
                        <x-ui.label>Subtotal</x-ui.label>
                        <x-ui.text class="font-semibold">${{ number_format((float) $selectedPurchase->subtotal, 2) }}</x-ui.text>
                    </div>

                    <div>
                        <x-ui.label>Total</x-ui.label>
                        <x-ui.text class="font-semibold">${{ number_format((float) $selectedPurchase->total, 2) }}</x-ui.text>
                    </div>
                </div>

                <div class="overflow-x-auto rounded-xl border border-neutral-200 bg-white shadow-sm">
                    <table class="min-w-full text-sm">
                        <thead class="bg-neutral-50 text-neutral-600">
                            <tr>
                                <th class="px-4 py-3 text-center font-semibold"></th>
                                <th class="px-4 py-3 text-left font-semibold">Medicamento</th>
                                <th class="px-4 py-3 text-left font-semibold">EAN</th>
                                <th class="px-4 py-3 text-right font-semibold">Solicitado</th>
                                <th class="px-4 py-3 text-center font-semibold w-60">Confirmado</th>
                                <th class="px-4 py-3 text-right font-semibold">Importe</th>
                            </tr>
                        </thead>

                        <tbody class="divide-y divide-neutral-200">
                            @forelse($selectedPurchase->details as $detail)
                                <tr wire:key="purchase-detail-{{ $detail->id }}">
                                    <td class="px-4 py-3 text-center">
                                        @if ($detail->source === 'extra')
                                            <span class="bg-amber-100 text-amber-800 px-2 py-1 rounded-full text-xs font-semibold">Extra</span>
                                        @elseif ($detail->medication?->trade_name != '')
                                            
                                        @else
                                            <span class="bg-red-100 text-red-600 px-2 py-1 rounded-full text-xs font-semibold"> Nuevo </span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 font-medium"> {{ $detail->medication?->name ?? 'Sin nombre' }} </td>
                                    <td class="px-4 py-3">{{ $detail->medication?->ean_code ?? '-' }}</td>
                                    <td class="px-4 py-3 text-right">{{ $detail->requested_quantity }}</td>
                                    @if ($selectedPurchase->status === 'in_progress')
                                        <td class="px-2 py-3 text-right w-60">
                                            <div class="flex items-center justify-end gap-2">
                                                <x-ui.button 
                                                    type="button" 
                                                    variant="outline" 
                                                    size="sm"
                                                    wire:click="decrementQuantity({{ $detail->id }})"
                                                    icon="minus"
                                                />

                                                <x-ui.input 
                                                    type="number" 
                                                    wire:model.live="adjustmentQuantities.{{ $detail->id }}"
                                                    wire:change="updateReceivedQuantity({{ $detail->id }})"
                                                    class="w-6 text-center"
                                                />

                                                <x-ui.button 
                                                    type="button" 
                                                    variant="outline" 
                                                    size="sm"
                                                    wire:click="incrementQuantity({{ $detail->id }})"
                                                    icon="plus"
                                                />
                                            </div>
                                        </td>
                                    @else
                                        <td class="px-2 py-3 text-right w-60">{{ $detail->confirmed_quantity }}</td>
                                    @endif
                                    <td class="px-4 py-3 text-right">${{ number_format((float) $detail->price, 2) }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="px-4 py-6 text-center text-neutral-500">
                                        Esta compra no tiene detalles registrados.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div class="w-full flex justify-end gap-3 pt-2">
                    @if ($selectedPurchase->status === 'in_progress')
                        <x-ui.button
                            type="button"
                            x-on:click="$data.close();"
                            icon="x-mark"
                            variant="outline"
                        >
                            Cancelar
                        </x-ui.button>

                        <x-ui.button
                            type="button"
                            wire:click="saveConfirmedQuantities"
                            icon="check"
                            variant="primary"
                            color="teal"
                        >
                            Guardar y recibir
                        </x-ui.button>
                    @else
                        <x-ui.button
                            type="button"
                            x-on:click="$data.close();"
                            wire:click="resetPurchaseDetails"
                            icon="x-mark"
                            variant="outline"
                        >
                            Cerrar
                        </x-ui.button>
                    @endif
                </div>
            </div>
        @endif
    </x-ui.modal>

    <x-ui.modal
        id="purchase-summary-modal"
        animation="fade"
        width="5xl"
        heading="Resumen de recepción"
        description="Compare las cantidades de la factura con las cantidades confirmadas"
        x-on:open-purchase-summary-modal.window="$data.open()"
        x-on:close-purchase-summary-modal.window="$data.close()"
    >
        @if($selectedPurchase && $showReceiptSummary)
            @php
                $extraDetails = $selectedPurchase->details->where('source', 'extra');
                $invoiceDetails = $selectedPurchase->details->where('source', '!=', 'extra');
                $totalReceived = $selectedPurchase->details->sum('received_quantity');
                $totalConfirmed = $selectedPurchase->details->sum('confirmed_quantity');
                $totalDifference = $totalConfirmed - $totalReceived;
            @endphp

            <div class="space-y-4">
                @foreach ([
                    ['title' => 'Medicamentos de la factura', 'details' => $invoiceDetails, 'extra' => false],
                    ['title' => 'Medicamentos extra', 'details' => $extraDetails, 'extra' => true],
                ] as $group)
                @if (!$group['extra'] || $group['details']->isNotEmpty())
                <div class="overflow-x-auto rounded-xl border border-neutral-200 bg-white shadow-sm">
                    <table class="min-w-full text-sm">
                        <caption class="px-4 py-3 text-left font-semibold {{ $group['extra'] ? 'bg-yellow-100 text-yellow-900' : 'bg-neutral-50 text-neutral-800' }}">
                            {{ $group['title'] }}
                        </caption>
                        <thead class="bg-neutral-50 text-neutral-600">
                            <tr>
                                <th class="px-4 py-3 text-left font-semibold">Medicamento</th>
                                <th class="px-4 py-3 text-right font-semibold">Recibido en factura</th>
                                <th class="px-4 py-3 text-right font-semibold">Confirmado</th>
                                <th class="px-4 py-3 text-right font-semibold">Diferencia</th>
                                <th class="px-4 py-3 text-left font-semibold">Excedente</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-200">
                            @foreach($group['details'] as $detail)
                                @php
                                    $received = (int) $detail->received_quantity;
                                    $confirmed = (int) $detail->confirmed_quantity;
                                    $difference = $confirmed - $received;
                                @endphp
                                <tr wire:key="purchase-summary-detail-{{ $detail->id }}" class="{{ $group['extra'] ? 'bg-yellow-50 text-yellow-900' : ($difference === 0 ? 'bg-green-50 text-green-800' : 'bg-red-50 text-red-800') }}">
                                    <td class="px-4 py-3 font-medium">{{ $detail->medication?->name ?? 'Sin nombre' }}</td>
                                    <td class="px-4 py-3 text-right">{{ $received }}</td>
                                    <td class="px-4 py-3 text-right">{{ $confirmed }}</td>
                                    <td class="px-4 py-3 text-right">{{ $difference }}</td>
                                    <td class="px-4 py-3">
                                        @if($confirmed > $received)
                                            <label class="inline-flex items-center gap-2">
                                                <input
                                                    type="checkbox"
                                                    wire:model.live="returnExcess.{{ $detail->id }}"
                                                    class="rounded border-neutral-300 text-teal-600 focus:ring-teal-500"
                                                >
                                                <span>Devolver excedente</span>
                                            </label>
                                        @else
                                            -
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="border-t-2 border-neutral-300 bg-neutral-50 font-semibold text-neutral-800">
                            <tr>
                                <td class="px-4 py-3">Totales</td>
                                <td class="px-4 py-3 text-right">{{ $group['details']->sum('received_quantity') }}</td>
                                <td class="px-4 py-3 text-right">{{ $group['details']->sum('confirmed_quantity') }}</td>
                                <td class="px-4 py-3 text-right">{{ $group['details']->sum('confirmed_quantity') - $group['details']->sum('received_quantity') }}</td>
                                <td class="px-4 py-3"></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                @endif
                @endforeach

                @if ($extraDetails->isNotEmpty())
                    <div class="flex flex-wrap justify-end gap-x-6 gap-y-1 text-sm font-semibold text-neutral-800">
                        <span>Totales generales:</span>
                        <span>Recibido en factura: {{ $totalReceived }}</span>
                        <span>Confirmado: {{ $totalConfirmed }}</span>
                        <span>Diferencia: {{ $totalDifference }}</span>
                    </div>
                @endif

                <div class="w-full flex justify-end gap-3 pt-2">
                    <x-ui.button
                        type="button"
                        wire:click="returnToPurchaseDetails"
                        icon="arrow-left"
                        variant="outline"
                    >
                        Regresar
                    </x-ui.button>
                    <x-ui.button
                        type="button"
                        wire:click="confirmPurchase"
                        icon="check"
                        variant="primary"
                        color="teal"
                    >
                        Confirmar
                    </x-ui.button>
                </div>
            </div>
        @endif
    </x-ui.modal>
</div>
