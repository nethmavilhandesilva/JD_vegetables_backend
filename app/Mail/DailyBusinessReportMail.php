<?php

namespace App\Mail;

use App\Services\DailyReportWorkbook;
use Carbon\Carbon;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\Log;

/** The owner's daily report: summary in the email, every report in full in the attached Excel file. */
class DailyBusinessReportMail extends Mailable
{
    private ?string $workbook = null;

    public function __construct(public array $report)
    {
        // The email is still worth sending when the Excel file cannot be made
        try {
            $this->workbook = (new DailyReportWorkbook())->make($report);
        } catch (\Throwable $e) {
            Log::error('Daily report: Excel file not made: ' . $e->getMessage());
        }
    }

    public function envelope(): Envelope
    {
        $t = $this->report['totals'];
        $prev = $this->report['previous']['sales'] ?? 0;
        $change = $prev > 0 ? round(($t['sales'] - $prev) / $prev * 100) : null;
        return new Envelope(subject: config('reports.shop_name') . ' · ' . Carbon::parse($this->report['date'])->format('D j M Y')
            . ' · Sales Rs. ' . number_format($t['sales']) . ($change ? ' (' . ($change > 0 ? '+' : '') . $change . '%)' : ''));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.daily-business-report', with: ['r' => $this->report, 'hasWorkbook' => $this->workbook !== null]);
    }

    public function attachments(): array
    {
        return $this->workbook === null ? [] : [
            Attachment::fromData(fn () => $this->workbook, 'Daily-Report-' . $this->report['date'] . '.xlsx')
                ->withMime('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
        ];
    }
}
