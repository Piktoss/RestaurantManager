<?php

declare(strict_types=1);

namespace App\Order\Form;

use App\Shared\Form\ActionForms;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class OrderActionForms
{
    public function __construct(private ActionForms $forms, private UrlGeneratorInterface $urls)
    {
    }

    public function forOrder(array $view): array
    {
        $id = (int) $view['order']['id'];
        $result = ['serve' => [], 'cancel' => [], 'menus' => []];
        foreach ($view['items'] as $item) {
            if ($item['status'] === 'READY') {
                $result['serve'][$item['id']] = $this->forms->button('serve_'.$item['id'], $this->urls->generate('order_item_serve', ['id' => $id, 'item' => $item['id']]));
            }
            if ($item['status'] === 'PENDING' && $item['ordered_menu_id'] === null) {
                $result['cancel'][$item['id']] = $this->forms->button('cancel_'.$item['id'], $this->urls->generate('order_item_cancel', ['id' => $id, 'item' => $item['id']]));
            }
        }
        foreach ($view['menus'] as $menu) {
            if ($menu['pending'] && !$menu['served'] && !$menu['cancelled']) {
                $result['menus'][$menu['id']] = $this->forms->button('cancel_menu_'.$menu['id'], $this->urls->generate('order_menu_cancel', ['id' => $id, 'menu' => $menu['id']]));
            }
        }
        foreach (['close', 'cancel'] as $action) {
            $result[$action] = $this->forms->button('order_'.$action.'_'.$id, $this->urls->generate('order_'.$action, ['id' => $id]));
        }

        return $result;
    }
}
