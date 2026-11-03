<?php

declare(strict_types=1);

namespace App\Enums;

enum InventoryMovementTypeEnum: string
{
    case PurchaseEntry = 'purchase_entry';
    case RoastGreenConsumption = 'roast_green_consumption';
    case RoastBulkOutput = 'roast_bulk_output';
    case PrepackBulkConsumption = 'prepack_bulk_consumption';
    case PrepackBagOutput = 'prepack_bag_output';
    case OrderReserve = 'order_reserve';
    case OrderCommitDeduction = 'order_commit_deduction';
    case OrderReleaseCancel = 'order_release_cancel';
    case ReturnRestock = 'return_restock';
    case ManualAdjustment = 'manual_adjustment';
    case WasteShrinkage = 'waste_shrinkage';

    public function label(): string
    {
        return match ($this) {
            self::PurchaseEntry => 'Entrada por Compra',
            self::RoastGreenConsumption => 'Consumo de Café Verde para Tueste',
            self::RoastBulkOutput => 'Producción de Café Tostado a Granel',
            self::PrepackBulkConsumption => 'Consumo de Granel para Pre-Empaque',
            self::PrepackBagOutput => 'Producción de Bolsas Empacadas',
            self::OrderReserve => 'Reserva por Pedido en Checkout',
            self::OrderCommitDeduction => 'Deducción Definitiva por Pedido Pagado',
            self::OrderReleaseCancel => 'Liberación de Reserva por Cancelación/Expiración',
            self::ReturnRestock => 'Reingreso por Devolución',
            self::ManualAdjustment => 'Ajuste Manual de Inventario',
            self::WasteShrinkage => 'Merma / Desperdicio',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

