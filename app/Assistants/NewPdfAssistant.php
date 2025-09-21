<?php

namespace App\Assistants;

use App\GeonamesCountry;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Spatie\PdfToText\Pdf;

class NewPdfAssistant extends PdfClient
{
    // Define constants for package types that match your schema
    const PACKAGE_TYPE_MAP = [
        'pallet' => 'pallet',
        'box' => 'carton',
        'crate' => 'other',
        // Add more mappings as needed
    ];


    public static function validateFormat(array $lines): bool
    { 
        // return true;
        //looks like this format if we have Loading/Delivery and Cargo markers
        $hasLoadingCompany = static::findLineContains($lines, 'Loading Company:') !== null;
        $hasDeliveryCompany = static::findLineContains($lines, 'Delivery Company:') !== null;
        $hasCargo = static::findLineContains($lines, 'Cargo Description:') !== null;
        return ($hasLoadingCompany && $hasDeliveryCompany && $hasCargo);
    }

    public function processLines(array $lines, ?string $attachment_filename = null): array
    {
        if (!static::validateFormat($lines)) {
            throw new \Exception("Invalid New PDF");
        }
       
        try {
            $data = [
                'attachment_filenames' => $attachment_filename ? [mb_strtolower($attachment_filename)] : [],
                'customer' => $this->extractCustomerDetails($lines),
                'loading_locations' => $this->extractLoadingLocations($lines),
                'destination_locations' => $this->extractDestinationLocations($lines),
                'cargos' => $this->extractCargos($lines),
                'order_reference' => $this->extractOrderReference($lines),
            ];

            // Optional top-level fields
            if ($container = $this->extractContainer($lines)) {
                $data['container'] = $container;
            }
            if (($freightPrice = $this->extractFreightPrice($lines)) !== null) {
                $data['freight_price'] = $freightPrice;
            }
            if ($currency = $this->extractFreightCurrency($lines)) {
                $data['freight_currency'] = $currency;
            }
            if ($tn = $this->extractTransportNumbers($lines)) {
                $data['transport_numbers'] = $tn;
            }
            if ($comment = $this->findLineWithPrefix($lines, 'Comment:')) {
                $data['comment'] = $comment;
            }
            if ($incoterms = $this->extractIncoterms($lines)) {
                $data['incoterms'] = $incoterms;
            }

            $this->createOrder($data);
            return $this->output;
            
        } catch (\Exception $e) {
            throw new \Exception("Failed to process PDF: " . $e->getMessage());
        }
    }

    /**
     * Extract customer details from PDF lines (matches company_address schema)
     */
    protected function extractCustomerDetails(array $lines): array
    {
        // Side defaults to 'sender' unless text suggests otherwise
        $side = 'sender';

        $country = $this->findLineWithPrefix($lines, 'Country:');
        $countryIso = $country ? GeonamesCountry::getIso($country) : null;

        $details = [
            'company' => $this->findLineWithPrefix($lines, 'Company:'),
        ];
        if ($v = $this->findLineWithPrefix($lines, 'Company code:')) { $details['company_code'] = $v; }
        if ($v = $this->findLineWithPrefix($lines, 'VAT code:')) { $details['vat_code'] = $v; }
        if ($v = $this->findLineWithPrefix($lines, 'Email:')) { $details['email'] = $v; }
        if ($v = $this->findLineWithPrefix($lines, 'Contact person:')) { $details['contact_person'] = $v; }
        if ($v = $this->findLineWithPrefix($lines, 'Street address:')) { $details['street_address'] = $v; }
        if ($v = $this->findLineWithPrefix($lines, 'City:')) { $details['city'] = $v; }
        if ($countryIso) { $details['country'] = $countryIso; }
        if ($v = $this->findLineWithPrefix($lines, 'Postal code:')) { $details['postal_code'] = $v; }
        if ($v = $this->findLineWithPrefix($lines, 'Comment:')) { $details['comment'] = $v; }

        return [
            'side' => $side,
            'details' => $details,
        ];
    }

    /**
     * Extract loading locations from PDF lines
     */
    protected function extractLoadingLocations(array $lines): array
    {
        $country = $this->findLineWithPrefix($lines, 'Loading Country:');
        $countryIso = $country ? GeonamesCountry::getIso($country) : null;

        $companyAddress = [
            'company' => $this->findLineWithPrefix($lines, 'Loading Company:'),
        ];
        if ($v = $this->findLineWithPrefix($lines, 'Loading Address:')) { $companyAddress['street_address'] = $v; }
        if ($v = $this->findLineWithPrefix($lines, 'Loading City:')) { $companyAddress['city'] = $v; }
        if ($v = $this->findLineWithPrefix($lines, 'Loading Postal Code:')) { $companyAddress['postal_code'] = $v; }
        if ($countryIso) { $companyAddress['country'] = $countryIso; }

        $time = $this->parseDateTimeWindowFromParts(
            $this->findLineWithPrefix($lines, 'Loading date:'),
            $this->findLineWithPrefix($lines, 'Loading Time:')
        );

        $location = [ 'company_address' => $companyAddress ];
        if ($time) { $location['time'] = $time; }

        return [ $location ];
    }

    /**
     * Extract destination locations from PDF lines
     */
    protected function extractDestinationLocations(array $lines): array
    {
        $country = $this->findLineWithPrefix($lines, 'Delivery Country:');
        $countryIso = $country ? GeonamesCountry::getIso($country) : null;

        $companyAddress = [
            'company' => $this->findLineWithPrefix($lines, 'Delivery Company:'),
        ];
        if ($v = $this->findLineWithPrefix($lines, 'Delivery Address:')) { $companyAddress['street_address'] = $v; }
        if ($v = $this->findLineWithPrefix($lines, 'Delivery City:')) { $companyAddress['city'] = $v; }
        if ($v = $this->findLineWithPrefix($lines, 'Delivery Postal Code:')) { $companyAddress['postal_code'] = $v; }
        if ($countryIso) { $companyAddress['country'] = $countryIso; }

        $time = $this->parseDateTimeWindowFromParts(
            $this->findLineWithPrefix($lines, 'Delivery Date:'),
            $this->findLineWithPrefix($lines, 'Delivery Time:')
        );

        $location = [ 'company_address' => $companyAddress ];
        if ($time) { $location['time'] = $time; }

        return [ $location ];
    }

    /**
     * Extract cargos from PDF lines
     */
    protected function extractCargos(array $lines): array
    {
        $packageTypeRaw = $this->findLineWithPrefix($lines, 'Package Type:') ?: 'pallet';
        $packageTypeKey = strtolower($packageTypeRaw);
        $packageType = static::PACKAGE_TYPE_MAP[$packageTypeKey] ?? 'pallet';

        $weight = $this->findLineWithPrefix($lines, 'Weight:');
        $volume = $this->findLineWithPrefix($lines, 'Volume:');
        $ldm    = $this->findLineWithPrefix($lines, 'LDM:');

        $item = [
            'title' => $this->findLineWithPrefix($lines, 'Cargo Description:') ?: 'General Cargo',
            'package_count' => (int)($this->findLineWithPrefix($lines, 'Quantity:') ?: 1),
            'package_type' => $packageType,
        ];
        if ($v = $this->findLineWithPrefix($lines, 'Cargo Number:')) { $item['number'] = $v; }
        if ($v = $this->findLineWithPrefix($lines, 'Cargo Type:')) { $item['type'] = strtolower($v); }
        if ($weight) { $item['weight'] = uncomma($weight); }
        if ($volume) { $item['volume'] = uncomma($volume); }
        if ($ldm)    { $item['ldm'] = uncomma($ldm); }

        // Optional booleans
        $adr = $this->findLineWithPrefix($lines, 'ADR:');
        if ($adr !== null) {
            $item['adr'] = Str::contains(strtolower($adr), ['yes', 'true', '1']);
        }
        $palletized = $this->findLineWithPrefix($lines, 'Palletized:');
        if ($palletized !== null) {
            $item['palletized'] = Str::contains(strtolower($palletized), ['yes', 'true', '1']);
        }
        $manualLoad = $this->findLineWithPrefix($lines, 'Manual Load:');
        if ($manualLoad !== null) {
            $item['manual_load'] = Str::contains(strtolower($manualLoad), ['yes', 'true', '1']);
        }

        return [ $item ];
    }

    protected function extractOrderReference(array $lines): string
    {
        return $this->findLineWithPrefix($lines, 'Order Reference:')
            ?: ($this->findLineWithPrefix($lines, 'Ref:') ?: 'UNKNOWN');
    }

    protected function extractContainer(array $lines): ?array
    {
        $out = [];
        if ($v = $this->findLineWithPrefix($lines, 'Container No:')) { $out['container_number'] = $v; }
        if ($v = $this->findLineWithPrefix($lines, 'Container Type:')) { $out['container_type'] = $v; }
        if ($v = $this->findLineWithPrefix($lines, 'Booking Ref:')) { $out['booking_reference'] = $v; }
        if ($v = $this->findLineWithPrefix($lines, 'Shipping Line:')) { $out['shipping_line'] = $v; }
        return $out ? $out : null;
    }

    protected function extractFreightPrice(array $lines): ?float
    {
        $v = $this->findLineWithPrefix($lines, 'Freight Price:');
        if (!$v) { return null; }
        $v = preg_replace('/[^0-9,\.]/', '', $v);
        return $v !== '' ? uncomma($v) : null;
    }

    protected function extractFreightCurrency(array $lines): ?string
    {
        $v = $this->findLineWithPrefix($lines, 'Currency:');
        if ($v && preg_match('/^(EUR|USD|GBP|PLN|ZAR)$/i', trim($v), $m)) {
            return strtoupper($m[1]);
        }
        return null;
    }

    protected function extractTransportNumbers(array $lines): ?string
    {
        return $this->findLineWithPrefix($lines, 'Truck:');
    }

    protected function extractIncoterms(array $lines): ?string
    {
        $v = $this->findLineWithPrefix($lines, 'Incoterms:');
        if ($v && preg_match('/^(CFR|CIF|CIP|CPT|DAT|DAP|DPU|DDP|EXW|FAS|FCA|FOB)$/i', trim($v), $m)) {
            return strtoupper($m[1]);
        }
        return null;
    }

    /**
     * Helper method to find a line that starts with the given prefix
     */
    protected function findLineWithPrefix(array $lines, string $prefix): ?string
    {
       
        foreach ($lines as $line) {
            if (Str::contains(trim($line), $prefix)) {
               return trim(Str::after($line, $prefix));
            }
        }
        return null;
    }

    /**
     * Helper to check presence without extracting suffix
     */
    protected static function findLineContains(array $lines, string $needle): ?string
    {
        foreach ($lines as $line) {
            if (Str::contains($line, $needle)) { return $line; }
        }
        return null;
    }

    /**
     * Parse date and optional time window into schema time_interval
     * Accepts date like: 2025-09-21 or 21.09.2025; time like: 08:00 or 08:00-16:00
     */
    protected function parseDateTimeWindowFromParts(?string $datePart, ?string $timePart): ?array
    {
        if (!$datePart && !$timePart) { return null; }

        // Determine date format heuristically
        $date = null;
        $datePart = $datePart ? trim($datePart) : '';
        if ($datePart !== '') {
            $date = $this->tryParseDate($datePart);
        } else {
            $date = Carbon::now();
        }

        if (!$date) { return null; }

        $from = $date->copy()->startOfDay();
        $to = null;

        if ($timePart) {
            $timePart = trim($timePart);
            if (preg_match('/^(\d{1,2}:\d{2})\s*-\s*(\d{1,2}:\d{2})$/', $timePart, $m)) {
                $from = Carbon::createFromFormat('Y-m-d H:i', $date->format('Y-m-d') . ' ' . $m[1]);
                $to = Carbon::createFromFormat('Y-m-d H:i', $date->format('Y-m-d') . ' ' . $m[2]);
            } elseif (preg_match('/^(\d{1,2}:\d{2})$/', $timePart, $m)) {
                $from = Carbon::createFromFormat('Y-m-d H:i', $date->format('Y-m-d') . ' ' . $m[1]);
            }
        }

        $out = [ 'datetime_from' => $from->toIso8601String() ];
        if ($to && !$to->equalTo($from)) { $out['datetime_to'] = $to->toIso8601String(); }
        return $out;
    }

    protected function tryParseDate(string $date): ?Carbon
    {
        $formats = ['Y-m-d', 'd.m.Y', 'd/m/Y', 'd-m-Y'];
        foreach ($formats as $fmt) {
            try {
                $dt = Carbon::createFromFormat($fmt, $date);
                if ($dt !== false) { return $dt; }
            } catch (\Throwable $e) {}
        }
        try {
            return Carbon::parse($date);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
