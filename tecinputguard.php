<?php
/**
 * Copyright 2026 Arte e Informatica di Loris Modena e C. s.a.s.
 *
 * @author    Tecnoacquisti.com <helpdesk@tecnoacquisti.com>
 * @copyright 2026 Arte e Informatica di Loris Modena e C. s.a.s.
 * @license   https://opensource.org/licenses/MIT MIT License
 * @version   1.1.0
 */
declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Narrow input guards for the legacy PrestaShop 8.2 login and cart paths.
 */
class TecInputGuard extends Module
{
    /**
     * Describe the module without changing authentication or cart policies.
     */
    public function __construct()
    {
        $this->name = 'tecinputguard';
        $this->tab = 'administration';
        $this->version = '1.1.0';
        $this->author = 'Tecnoacquisti.com';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '8.2.0', 'max' => '8.2.99'];

        parent::__construct();

        $this->displayName = $this->l('Login and cart input guard');
        $this->description = $this->l('Guards PrestaShop 8.2 against invalid login input types (issue #42963) and malformed cart quantities (issue #31570), and corrects session lifetime and HTTPS cookie flags on reviewed versions.');
        $this->confirmUninstall = $this->l('Remove the input and cookie guards and restore the original core behavior?');
    }

    /**
     * Refuse an installation that cannot activate the required overrides.
     *
     * @return bool
     */
    public function install(): bool
    {
        if (Configuration::get('PS_DISABLE_OVERRIDES')) {
            $this->_errors[] = $this->l('Enable PrestaShop overrides before installing this module.');

            return false;
        }

        return parent::install() && $this->installCookieGuards();
    }

    private const LIFETIME = 'TECINPUTGUARD_SESSION_LIFETIME';
    private const SECURE = 'TECINPUTGUARD_COOKIE_SECURE';

    /** Initialize defaults once and keep explicit opt-outs during upgrades. */
    public function installCookieGuards(): bool
    {
        foreach ([self::LIFETIME, self::SECURE] as $key) {
            if (!Configuration::hasKey($key) && !Configuration::updateValue($key, 1)) {
                return false;
            }
        }

        return $this->registerHook([
            'actionDispatcherBefore',
            'actionFrontControllerInitAfter',
            'displayMaintenance',
            'actionOutputHTMLBefore',
        ]);
    }

    public function uninstall(): bool
    {
        return parent::uninstall()
            && Configuration::deleteByName(self::LIFETIME)
            && Configuration::deleteByName(self::SECURE);
    }

    /** The legacy dispatcher runs after PrestaShop has started the PHP session. */
    public function hookActionDispatcherBefore(array $params): void
    {
        $this->protectCookies();
    }

    /** Allowed maintenance visitors reach this hook after the employee cookie check. */
    public function hookActionFrontControllerInitAfter(array $params): void
    {
        $this->protectCookies();
    }

    /** Handle the maintenance response before the controller exits. */
    public function hookDisplayMaintenance(array $params): string
    {
        $this->protectCookies();

        return '';
    }

    public function hookActionOutputHTMLBefore(array $params): void
    {
        $this->protectCookies();
    }

    private function protectCookies(): void
    {
        require_once __DIR__ . '/src/CookiePolicy.php';
        if (headers_sent() || !\TecInputGuard\CookiePolicy::supports(_PS_VERSION_)) {
            return;
        }

        $secure = (bool) Configuration::get(self::SECURE)
            && Configuration::get('PS_SSL_ENABLED')
            && Configuration::get('PS_SSL_ENABLED_EVERYWHERE')
            && Tools::usingSecureMode();
        $duration = 0;
        if (Configuration::get(self::LIFETIME) && session_status() === PHP_SESSION_ACTIVE) {
            $key = defined('_PS_ADMIN_DIR_') ? 'PS_COOKIE_LIFETIME_BO' : 'PS_COOKIE_LIFETIME_FO';
            $hours = (int) Configuration::get($key);
            if ($hours > 0 && $hours <= intdiv(PHP_INT_MAX - time(), 3600)) {
                $duration = $hours * 3600;
            }
        }
        if (!$secure && !$duration) {
            return;
        }

        $cookies = [];
        $changed = false;
        $now = time();
        foreach (headers_list() as $line) {
            if (stripos($line, 'Set-Cookie:') !== 0) {
                continue;
            }

            $updated = \TecInputGuard\CookiePolicy::apply(
                $line,
                $secure,
                (string) session_name(),
                (string) session_id(),
                $duration,
                $now
            );
            $cookies[] = $updated;
            $changed = $changed || $updated !== $line;
        }

        if ($changed) {
            header_remove('Set-Cookie');
            foreach ($cookies as $cookie) {
                header($cookie, false);
            }
        }
    }

    /** Render both controls through the native module configuration form. */
    public function getContent(): string
    {
        require_once __DIR__ . '/src/CookiePolicy.php';
        if (!\TecInputGuard\CookiePolicy::supports(_PS_VERSION_)) {
            return $this->displayWarning($this->l('Cookie protection is inactive on this unreviewed patch.'));
        }

        $options = [
            self::LIFETIME => $this->l('Correct the PHP session cookie lifetime'),
            self::SECURE => $this->l('Add Secure to PrestaShop cookies on HTTPS-only shops'),
        ];
        $message = '';
        $action = 'submitTecInputGuard';
        $token = Tools::getAdminTokenLite('AdminModules');
        if (isset($_POST[$action])) {
            $submitted = Tools::getValue('token');
            if (!is_string($submitted) || !hash_equals($token, $submitted)) {
                return $this->displayError($this->l('Invalid security token.'));
            }
            foreach (array_keys($options) as $key) {
                if (!isset($_POST[$key]) || !in_array($_POST[$key], ['0', '1'], true)) {
                    return $this->displayError($this->l('Choose Yes or No for each option.'));
                }
            }
            foreach (array_keys($options) as $key) {
                if (!Configuration::updateValue($key, (int) $_POST[$key])) {
                    return $this->displayError($this->l('Could not save the cookie settings.'));
                }
            }
            $message = $this->displayConfirmation($this->l('Cookie settings saved.'));
        }

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->show_toolbar = false;
        $helper->submit_action = $action;
        $helper->token = $token;
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $inputs = [];
        foreach ($options as $key => $label) {
            $helper->fields_value[$key] = (int) Configuration::get($key);
            $inputs[] = [
                'type' => 'switch',
                'label' => $label,
                'name' => $key,
                'is_bool' => true,
                'values' => [
                    ['id' => $key . '_on', 'value' => 1, 'label' => $this->l('Yes')],
                    ['id' => $key . '_off', 'value' => 0, 'label' => $this->l('No')],
                ],
            ];
        }

        return $message . $helper->generateForm([['form' => [
            'legend' => ['title' => $this->l('Cookie protection')],
            'input' => $inputs,
            'submit' => ['title' => $this->l('Save')],
        ]]]);
    }
}
