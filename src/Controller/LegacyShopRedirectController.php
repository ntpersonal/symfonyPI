<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;

class LegacyShopRedirectController extends AbstractController
{
    #[Route('/shop', name: 'legacy_shop_index_redirect')]
    public function indexRedirect(Request $request): RedirectResponse
    {
        $url = $this->generateUrl('app_shop');
        $query = $request->getQueryString();
        if ($query) {
            $url .= '?' . $query;
        }
        return $this->redirect($url, 301);
    }

    #[Route('/shop/cart', name: 'legacy_shop_cart_redirect')]
    public function cartRedirect(Request $request): RedirectResponse
    {
        $url = $this->generateUrl('app_shop_cart');
        $query = $request->getQueryString();
        if ($query) {
            $url .= '?' . $query;
        }
        return $this->redirect($url, 301);
    }

    #[Route('/shop/checkout', name: 'legacy_shop_checkout_redirect')]
    public function checkoutRedirect(Request $request): RedirectResponse
    {
        $url = $this->generateUrl('app_shop_checkout');
        $query = $request->getQueryString();
        if ($query) {
            $url .= '?' . $query;
        }
        return $this->redirect($url, 301);
    }

    #[Route('/shop/image-search', name: 'legacy_shop_image_search_redirect')]
    public function imageSearchRedirect(Request $request): RedirectResponse
    {
        $url = $this->generateUrl('app_shop_image_search');
        $query = $request->getQueryString();
        if ($query) {
            $url .= '?' . $query;
        }
        return $this->redirect($url, 301);
    }

    #[Route('/shop/add/{id}', name: 'legacy_shop_add_redirect')]
    public function addRedirect(Request $request, $id): RedirectResponse
    {
        $url = $this->generateUrl('cart_add', ['id' => $id]);
        $query = $request->getQueryString();
        if ($query) {
            $url .= '?' . $query;
        }
        return $this->redirect($url, 301);
    }

    #[Route('/shop/update-quantity/{id}', name: 'legacy_shop_update_quantity_redirect')]
    public function updateQuantityRedirect(Request $request, $id): RedirectResponse
    {
        $url = $this->generateUrl('cart_update_quantity', ['id' => $id]);
        $query = $request->getQueryString();
        if ($query) {
            $url .= '?' . $query;
        }
        return $this->redirect($url, 301);
    }

    #[Route('/shop/remove/{id}', name: 'legacy_shop_remove_redirect')]
    public function removeRedirect(Request $request, $id): RedirectResponse
    {
        $url = $this->generateUrl('cart_remove', ['id' => $id]);
        $query = $request->getQueryString();
        if ($query) {
            $url .= '?' . $query;
        }
        return $this->redirect($url, 301);
    }

    #[Route('/shop/clear', name: 'legacy_shop_clear_redirect')]
    public function clearRedirect(Request $request): RedirectResponse
    {
        $url = $this->generateUrl('cart_clear');
        $query = $request->getQueryString();
        if ($query) {
            $url .= '?' . $query;
        }
        return $this->redirect($url, 301);
    }

    #[Route('/shop/product/{id}', name: 'legacy_shop_product_redirect')]
    public function productRedirect(Request $request, $id): RedirectResponse
    {
        $url = $this->generateUrl('app_product_details', ['id' => $id]);
        $query = $request->getQueryString();
        if ($query) {
            $url .= '?' . $query;
        }
        return $this->redirect($url, 301);
    }
}