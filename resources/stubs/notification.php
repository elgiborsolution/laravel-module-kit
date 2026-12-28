<?php
use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
/** @var string $event */
/** @var string $class */
/** @var array{to: string, channels: list<string>, template: string} $notification */
$ns = $c->namespace.'\\Notifications\\'.$s->model;
$ch = $notification['channels'];
$uses = ['Illuminate\\Bus\\Queueable', 'Illuminate\\Contracts\\Queue\\ShouldQueue', 'Illuminate\\Notifications\\Notification'];
if (in_array('whatsapp', $ch, true)) {
    $uses[] = 'ESolution\\WhatsApp\\Notifications\\WhatsAppMessage';
}
if (in_array('esolution-email', $ch, true)) {
    $uses[] = 'ESolution\\LaravelEmail\\Notifications\\EmailMessage';
}
$singular = str_replace('%', '%%', $s->singular);
$text = match ($event) {
    'submitted' => "{$singular} %s needs your approval.",
    'approved' => "{$singular} %s was approved.",
    'rejected' => "{$singular} %s was rejected.",
    'returned' => "{$singular} %s was returned for revision.",
    default => "{$singular} %s: {$event}.",
};
?>
<?= "<?php\n" ?>

namespace <?= $ns ?>;

<?= Context::uses($uses, $ns) ?>


/**
 * <?= Php::comment($s->singular) ?> <?= $event ?> (to the <?= $notification['to'] ?>). Queued; send after commit. Scalars only, so the
 * queued payload never holds a model of another tenant. WhatsApp needs an approved template "<?= $notification['template'] ?>".
 * <?= $c->header() ?>

 */
class <?= $class ?> extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $recordId, // not $id: Notification::$id is the notification's own uuid
        public readonly string $reference,
        public readonly ?string $tenant = null,
        public readonly ?string $reason = null,
    ) {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return <?= Php::arr($ch) ?>;
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => <?= Php::str($s->key().'.'.$event) ?>,
            'id' => $this->recordId,
            'reference' => $this->reference,
            'reason' => $this->reason,
            'message' => $this->message(),
        ];
    }
<?php if (in_array('whatsapp', $ch, true)): ?>

    public function toWhatsApp(object $notifiable): WhatsAppMessage
    {
<?php if (in_array($event, ['rejected', 'returned'], true)): ?>
        // Template body: {{1}} reference, {{2}} reason (a template has a fixed parameter count).
        $parameters = [['type' => 'text', 'text' => $this->reference], ['type' => 'text', 'text' => $this->reason ?? '-']];
<?php else: ?>
        // Template body: {{1}} reference.
        $parameters = [['type' => 'text', 'text' => $this->reference]];
<?php endif; ?>

        return WhatsAppMessage::template(<?= Php::str($notification['template']) ?>, 'id', [['type' => 'body', 'parameters' => $parameters]])
            ->tenant($this->tenant);
    }
<?php endif; ?>
<?php if (in_array('esolution-email', $ch, true)): ?>

    public function toEsolutionEmail(object $notifiable): EmailMessage
    {
        $reason = $this->reason === null ? '' : '<p>'.e($this->reason).'</p>';

        return (new EmailMessage)->subject($this->message())
            ->html('<p>'.e($this->message()).'</p>'.$reason)
            ->text($this->message().($this->reason === null ? '' : "\n\n".$this->reason));
    }
<?php endif; ?>

    private function message(): string
    {
        return sprintf(<?= Php::str($text) ?>, $this->reference);
    }
}
