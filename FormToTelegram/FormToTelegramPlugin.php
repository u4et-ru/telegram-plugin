<?php declare(strict_types=1);

namespace Plugin\FormToTelegram;

use App\Domain\AbstractPlugin;
use App\Domain\Service\Form\DataService as FormDataService;
use App\Domain\Service\Form\FormService;
use App\Domain\Service\Parameter\ParameterService;
use Psr\Container\ContainerInterface;
use Slim\Psr7\Request;
use Slim\Psr7\Response;

class FormToTelegramPlugin extends AbstractPlugin
{
    const NAME = 'Form2TelegramPlugin';
    const TITLE = 'Form to Telegram';
    const DESCRIPTION = 'Plugin duplicates form messages as text in telegram bot';
    const AUTHOR = 'Aleksey Ilyin';
    const AUTHOR_SITE = 'https://github.com/getwebspace';
    const VERSION = '2.2.1';

    const DEFAULT_API_URL = 'https://telegram-api.u4et.ru/bot';

    public function __construct(ContainerInterface $container)
    {
        parent::__construct($container);

        $self = $this;

        $this->addSettingsField([
            'label' => 'Token',
            'description' => 'The key can be obtained from <a href="https://t.me/BotFather" target="_blank">@BotFather</a> after creating a new bot',
            'type' => 'text',
            'name' => 'token',
        ]);
        $this->addSettingsField([
            'label' => 'API URL',
            'description' => 'Telegram Bot API base URL, the bot token is appended to it',
            'type' => 'text',
            'name' => 'api_url',
            'args' => [
                'value' => $this->parameter('Form2TelegramPlugin_api_url', self::DEFAULT_API_URL),
                'placeholder' => self::DEFAULT_API_URL,
            ],
        ]);
        $this->addSettingsField([
            'label' => 'Substitutions',
            'description' => 'Used to replace field names with human-readable headers',
            'type' => 'textarea',
            'name' => 'replaces',
            'message' => 'Ex: email:E-Mail',
        ]);
        $this->addSettingsField([
            'label' => 'Saved Chat IDs',
            'type' => 'textarea',
            'name' => 'config',
            'message' => 'Divisor semicolon',
            'args' => [
                'value' => $this->parameter('Form2TelegramPlugin_config', ''),
            ],
        ]);

        // subscribe events
        $this
            // заказ с сайта и заказ через API (Telegram-бот, /api/v1/catalog/order, /api/tm/v1/reserve)
            ->subscribe(['common:catalog:order:create', 'api:catalog:order:create'], [$self, 'tg_send_order'])
            ->subscribe('common:form:create', [$self, 'tg_send_form'])
            // новый отзыв в гостевой книге
            ->subscribe('common:guestbook:create', [$self, 'tg_send_guestbook']);
    }

    public final function tg_send_order($order)
    {
        $homepage = $this->parameter('common_homepage', '');
        $replaces = $this->parameter('Form2TelegramPlugin_replaces', '');

        if ($order) {
            /** @var \App\Domain\Models\CatalogOrder $order */
            $user = $order->user_uuid
                ? \App\Domain\Models\User::firstWhere(['uuid' => (string) $order->user_uuid])
                : null;
            $delivery = $order->delivery ?? [];

            $args = [
                'name' => $user ? $user->name() : ($delivery['client'] ?? ''),
                'phone' => $user && $user->phone ? (string) $user->phone : (string) $order->phone,
                'email' => $user && $user->email ? (string) $user->email : (string) $order->email,
                'address' => $delivery['address'] ?? '',
                'comment' => (string) $order->comment,
                'price' => $order->totalSum(),
            ];

            $body = '';
            foreach ($args as $key => $value) {
                if ($key === 'recaptcha') continue;
                $body .= "**{$key}**: {$value}\n";
            }

            if ($replaces) {
                foreach (explode(PHP_EOL, $replaces) as $str) {
                    $buf = explode(':', $str);

                    if (!empty($buf) && $buf[0] && $buf[1]) {
                        $body = str_replace('**' . $buf[0] . '**', '**' . $buf[1] . '**', $body);
                    }
                }
            }

            $body .= "\n" . $this->renderOrderProductsTable($order->products);

            $body .= "\n[CUP]({$homepage}cup/catalog/order/{$order->uuid}/invoice)";

            foreach ($this->getChatIds() as $chatId) {
                $this->sendRichChatMessage($chatId, $body);
            }
        }
    }

    public final function tg_send_form($formData)
    {
        $homepage = $this->parameter('common_homepage', '');
        $replaces = $this->parameter('Form2TelegramPlugin_replaces', '');

        if ($formData) {
            $data = $formData['data'] ?? [];

            $body = '';
            foreach ($data as $key => $value) {
                if ($key === 'recaptcha') continue;

                // an unpaired "_" or "*" (common in e-mails) makes Telegram refuse the whole message
                $value = is_array($value) ? implode(', ', $value) : $value;
                $body .= "*{$key}*: {$this->escapeMarkdown((string) $value)}\n";
            }

            if ($replaces) {
                foreach (explode(PHP_EOL, $replaces) as $str) {
                    $buf = explode(':', $str);

                    if (!empty($buf) && $buf[0] && $buf[1]) {
                        $body = str_replace('*' . $buf[0] . '*', '*' . trim($buf[1]) . '*', $body);
                    }
                }
            }

            //$body .= "\n[CUP]({$homepage}cup/form/{$form->getUuid()}/view/{$formData->getUuid()})";

            foreach ($this->getChatIds() as $chatId) {
                $this->sendChatMessage($chatId, $body);
            }
        }
    }

    public final function tg_send_guestbook($entry)
    {
        if (!$entry) {
            return;
        }

        /** @var \App\Domain\Models\GuestBook $entry */
        $homepage = $this->parameter('common_homepage', '');

        $body = "*Новый отзыв в гостевой книге*\n\n";
        $body .= '*' . $this->escapeMarkdown('Имя') . '*: ' . $this->escapeMarkdown((string) $entry->name) . "\n";
        $body .= '*E-Mail*: ' . $this->escapeMarkdown((string) $entry->email) . "\n\n";
        $body .= $this->escapeMarkdown((string) $entry->message) . "\n\n";
        $body .= "[Открыть в CUP]({$homepage}cup/guestbook/{$entry->uuid}/edit)";

        foreach ($this->getChatIds() as $chatId) {
            $this->sendChatMessage($chatId, $body);
        }
    }

    // legacy Markdown of the Bot API: these characters open entities
    protected function escapeMarkdown($value): string
    {
        return str_replace(['\\', '_', '*', '`', '['], ['\\\\', '\\_', '\\*', '\\`', '\\['], (string) $value);
    }

    /**
     * @param \Illuminate\Support\Collection<\App\Domain\Models\CatalogProduct> $products
     */
    protected function renderOrderProductsTable($products): string
    {
        if (!$products || $products->isEmpty()) {
            return '';
        }

        $table = "| Наименование | Колво | Цена | Всего |\n";
        $table .= "|:--------|----:|------:|------:|\n";

        foreach ($products as $product) {
            /** @var \App\Domain\Models\CatalogProduct $product */
            $table .= sprintf(
                "| %s | %s | %s | %s |\n",
                $this->escapeTableCell($product->title),
                $this->escapeTableCell((string) $product->totalCount()),
                $this->escapeTableCell(number_format($product->totalPrice(), 2, '.', '')),
                $this->escapeTableCell(number_format($product->totalSum(), 2, '.', ''))
            );
        }

        return $table;
    }

    protected function escapeTableCell($value): string
    {
        return str_replace(
            ['\\', '|', '*', '_', '`', '[', ']', '~'],
            ['\\\\', '\\|', '\\*', '\\_', '\\`', '\\[', '\\]', '\\~'],
            (string) $value
        );
    }

    protected function getChatIds()
    {
        $response = $this->api('getUpdates');
        $output = explode(';', $this->parameter('Form2TelegramPlugin_config', ''));

        if (!empty($response['ok']) && $response['ok'] === true) {
            foreach ($response['result'] as $row) {
                $output[] = $row['message']['chat']['id'] ?? -1;
            }
            $output = array_unique($output);
            $this->parameter_set('Form2TelegramPlugin_config', implode(';', $output));
        }

        return $output;
    }

    protected function sendChatMessage($chatId, $message = '')
    {
        return $this->api('sendMessage', [
            'chat_id' => $chatId,
            'text' => $message,
            'parse_mode' => 'Markdown',
        ]);
    }

    // uses Bot API 10.2 rich messages (sendRichMessage) so tables are rendered natively
    protected function sendRichChatMessage($chatId, $markdown = '')
    {
        return $this->api('sendRichMessage', [
            'chat_id' => $chatId,
            'rich_message' => json_encode(['markdown' => $markdown], JSON_UNESCAPED_UNICODE),
        ]);
    }

    protected function api($endpoint, $params = [])
    {
        if (($token = $this->parameter('Form2TelegramPlugin_token', '')) !== '') {
            $base = rtrim($this->parameter('Form2TelegramPlugin_api_url', self::DEFAULT_API_URL) ?: self::DEFAULT_API_URL, '/');
            $url = "{$base}{$token}/{$endpoint}?" . http_build_query($params);

            $this->logger->info('TelegramBot: request', $params);

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
            curl_setopt($ch, CURLOPT_HEADER, 1);
            $response = curl_exec($ch);
            curl_close($ch);

            $this->logger->info('TelegramBot: response', ['response' => $response]);

            if ($response) {
                return json_decode($response, true);
            }
        }

        return null;
    }

    protected function parameter_set($key, $value): array
    {
        $parameterService = $this->container->get(ParameterService::class);

        if (($this->parameter($key)) !== null) {
            $parameterService->update($key, ['key' => $key, 'value' => $value]);
        } else {
            $parameterService->create(['key' => $key, 'value' => $value]);
        }

        return [$key => $value];
    }
}
