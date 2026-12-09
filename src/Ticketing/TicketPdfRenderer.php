<?php

declare(strict_types=1);

namespace App\Ticketing;

use App\Entity\Order;
use Dompdf\Dompdf;
use Dompdf\Options;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Twig\Environment;

final readonly class TicketPdfRenderer
{
    public function __construct(
        private Environment $twig,
        private TicketSigner $signer,
    ) {
    }

    public function render(Order $order): string
    {
        $writer = new PngWriter();
        $qrCodes = [];
        foreach ($order->getTickets() as $ticket) {
            $qrCode = new QrCode(
                data: $this->signer->sign($ticket->getCode()),
                errorCorrectionLevel: ErrorCorrectionLevel::Medium,
                size: 260,
                margin: 8,
            );
            $qrCodes[$ticket->getCode()] = $writer->write($qrCode)->getDataUri();
        }

        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setDefaultFont('DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->twig->render('pdf/tickets.html.twig', [
            'order' => $order,
            'qr_codes' => $qrCodes,
        ]));
        $dompdf->setPaper('A4');
        $dompdf->render();

        return (string) $dompdf->output();
    }
}
