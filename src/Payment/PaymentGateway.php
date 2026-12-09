<?php

declare(strict_types=1);

namespace App\Payment;

use App\Entity\Order;

/**
 * Le reste de l'application ne connaît que cette interface : changer de prestataire
 * (Stripe, Adyen, PayPlug...) ne touche ni aux contrôleurs ni au domaine.
 */
interface PaymentGateway
{
    /** @return string l'URL vers laquelle rediriger l'acheteur pour payer */
    public function startPayment(Order $order): string;
}
