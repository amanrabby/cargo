<?php

namespace App\Assistants;

class CustomPdfAssistant extends PdfClient
{
    /**
     * Validates if the given PDF lines match the expected format for this assistant.
     * 
     * @param array $lines Plain text lines extracted from PDF
     * @return bool
     */
    public static function validateFormat(array $lines): bool
    {
        // Implement your format validation logic here
        // Return true if the format matches, false otherwise
        return true;
    }

    /**
     * Processes the PDF lines and creates an order.
     * 
     * @param array $lines Plain text lines extracted from PDF
     * @param string|null $attachment_filename Filename of the PDF
     * @return void
     */
    public function processLines(array $lines, ?string $attachment_filename = null): void
    {
        // Parse the PDF lines and extract the required data
        $data = $this->parsePdfLines($lines, $attachment_filename);
        
        // Create the order using the parent class method
        $this->createOrder($data);
    }

    /**
     * Parses the PDF lines and returns the data in the required format.
     * 
     * @param array $lines Plain text lines extracted from PDF
     * @param string|null $filename Optional filename
     * @return array The parsed data in the order schema format
     */
    protected function parsePdfLines(array $lines, ?string $filename = null): array
    {
        // Implement your PDF parsing logic here
        // This is a basic example - customize according to your PDF structure
        
        $data = [
            'attachment_filenames' => $filename ? [$filename] : [],
            'customer' => [
                'side' => 'sender', // or 'receiver' or 'none' based on your logic
                'details' => [
                    'company' => 'Company Name',
                    // Add other company details as needed
                ]
            ],
            'loading_locations' => [
                [
                    'company_address' => [
                        'company' => 'Loading Company',
                        // Add other address details as needed
                    ],
                    'time' => [
                        'from' => '2025-01-01T09:00:00+01:00',
                        'to' => '2025-01-01T17:00:00+01:00'
                    ]
                ]
            ],
            'destination_locations' => [
                [
                    'company_address' => [
                        'company' => 'Destination Company',
                        // Add other address details as needed
                    ]
                ]
            ],
            'cargos' => [
                [
                    'title' => 'Sample Cargo',
                    'package_count' => 1,
                    'package_type' => 'EPAL',
                    'weight_kg' => 1000,
                    'volume_m3' => 1.2,
                    'description' => 'Sample cargo description'
                ]
            ]
        ];

        return $data;
    }
}
