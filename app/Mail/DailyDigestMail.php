<?php

namespace App\Mail;

use App\Models\DailyDigest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The Morning Round-Up by email, for managers and admins. Queued, so the
 * scheduled run hands it to the worker and Amazon SES sends it.
 */
class DailyDigestMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public DailyDigest $digest)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Morning Round-Up for ' . $this->digest->digest_date->format('l, j M Y'));
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.daily-digest', with: [
            'date'     => $this->digest->digest_date->format('l, j M Y'),
            'sections' => self::sections($this->digest->content),
            'writer'   => $this->digest->source === 'claude' ? 'Claude' : 'Ronda, from the day\'s figures',
            'url'      => url('/index'),
        ]);
    }

    /** The digest's section labels, as DailyDigestService writes them. */
    private const LABELS = ['Summary', 'Focus alerts', 'Team', 'Focus today'];

    /**
     * The digest's sections, each label with the lines under it. A label may
     * share its line with the first sentence ("Summary: Good morning…").
     *
     * @return array<int, array{title: string, lines: string[]}>
     */
    public static function sections(string $content): array
    {
        $labels   = implode('|', array_map(fn ($label) => preg_quote($label, '/'), self::LABELS));
        $sections = [];
        foreach (preg_split('/\R/', trim($content)) as $raw) {
            $line = trim($raw);
            if ($line === '') {
                continue;
            }
            if (preg_match("/^({$labels}):\s*(.*)$/i", $line, $label)) {
                $sections[] = ['title' => ucfirst($label[1]), 'lines' => $label[2] !== '' ? [$label[2]] : []];
                continue;
            }
            if ($sections === []) {
                $sections[] = ['title' => '', 'lines' => []];
            }
            $sections[count($sections) - 1]['lines'][] = $line;
        }

        return $sections;
    }
}
