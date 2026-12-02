<?php

declare(strict_types=1);

namespace App\Purchasing\Repository;

use App\Shared\DTO\Listing;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class PurchasingViewRepository
{
    public function __construct(private Connection $db)
    {
    }

    public function suppliers(): array
    {
        return $this->db->fetchAllAssociative('SELECT id, name, email, phone, address, is_active FROM supplier ORDER BY name');
    }

    public function supplier(int $id): array
    {
        return $this->db->fetchAssociative('SELECT id, name, email, phone, address, is_active FROM supplier WHERE id = ?', [$id]) ?: throw new NotFoundHttpException();
    }

    public function products(): array
    {
        return $this->db->fetchAllAssociative('SELECT p.id, p.ingredient_id, p.name, p.brand, p.barcode, p.package_quantity, p.allergen_status, p.allergens, p.traces, i.name AS ingredient_name, i.unit FROM purchased_product p JOIN ingredient i ON i.id = p.ingredient_id ORDER BY p.name');
    }

    public function product(int $id): array
    {
        return $this->db->fetchAssociative('SELECT id, ingredient_id, name, brand, barcode, package_quantity FROM purchased_product WHERE id = ?', [$id]) ?: throw new NotFoundHttpException();
    }

    public function purchases(int $page = 1): Listing
    {
        $total = (int) $this->db->fetchOne('SELECT count(*) FROM purchase');
        $page = max(1, min($page, max(1, (int) ceil($total / 24))));
        $rows = $this->db->fetchAllAssociative('SELECT p.id, p.reference, p.status, p.created_at, p.received_at, s.name AS supplier_name FROM purchase p JOIN supplier s ON s.id = p.supplier_id ORDER BY p.created_at DESC, p.id DESC LIMIT 24 OFFSET '.(($page - 1) * 24));

        return new Listing($rows, $total, $page);
    }

    public function purchase(int $id): array
    {
        return $this->db->fetchAssociative('SELECT p.id, p.reference, p.status, p.created_at, p.received_at, p.supplier_id, s.name AS supplier_name FROM purchase p JOIN supplier s ON s.id = p.supplier_id WHERE p.id = ?', [$id]) ?: throw new NotFoundHttpException();
    }

    public function lines(int $id): array
    {
        return $this->db->fetchAllAssociative('SELECT l.product_id, l.quantity, l.package_quantity_snapshot, l.unit_price, p.name, i.unit FROM purchase_item l JOIN purchased_product p ON p.id = l.product_id JOIN ingredient i ON i.id = p.ingredient_id WHERE l.purchase_id = ? ORDER BY l.id', [$id]);
    }
}
