<?php

declare(strict_types=1);

namespace App\Shared\Enum;

enum Capability
{
    case ManageCatalog;
    case Production;
    case Waste;
    case Purchasing;
    case Inventory;
    case Orders;
    case Kitchen;
    case Serve;
    case ViewBill;
    case Financial;
}
