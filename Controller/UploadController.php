<?php

namespace Kanboard\Plugin\ModMenu\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\ModMenu\Model\DirectoryClient;
use Kanboard\Plugin\ModMenu\Model\MutationGuard;
use Kanboard\Plugin\ModMenu\Model\PluginManager;
use Kanboard\Plugin\ModMenu\Exception\ModMenuException;

/**
 * WordPress-style zip upload. GET renders the upload form; POST validates the
 * uploaded archive and installs it via PluginManager.
 */
class UploadController extends BaseController
{
    public function upload()
    {
        if (! $this->userSession->isAdmin()) {
            throw new AccessForbiddenException();
        }

        if ($this->request->isPost()) {
            $this->checkCSRFForm();
            $manager = $this->manager();
            $messages = $manager->recoverInterrupted($recovery);
            $blocked = ($recovery['status'] ?? 'complete') !== 'complete';
            $recoveryFailed = $blocked
                || array_any($recovery['journals'] ?? [], static fn (array $journal): bool => $journal['outcome'] === 'damaged');
            $notice = '';
            if ($messages !== []) {
                $success = $this->flash->getMessage('success');
                $failure = $this->flash->getMessage('failure');
                $notice = trim($success . ' ' . $failure . ' ' . implode(' ', $messages));
                $recoveryFailed = $recoveryFailed || $failure !== '';
                $this->flash->setMessage($recoveryFailed ? 'failure' : 'success', $notice);
            }

            [$message, $uploadFailed] = $blocked ? ['', true] : $this->handleUpload($manager);
            $message = trim($message . ' ' . $notice);
            if ($uploadFailed || $recoveryFailed) {
                if ($notice !== '') {
                    $this->flash->getMessage('success');
                }
                $this->flash->failure($message);
            } else {
                $this->flash->success($message);
            }
            $this->response->redirect($this->helper->url->to('ModMenuController', 'show', ['plugin' => 'ModMenu']));
            return;
        }

        $manager = $this->manager();
        $this->response->html($this->helper->layout->config('ModMenu:settings/upload', [
            'title' => t('ModMenu'),
            'tab' => 'upload',
            'is_configured' => $manager->isConfigured(),
        ]));
    }

    /** @return array{string, bool} The upload message and whether the upload failed. */
    private function handleUpload(PluginManager $manager): array
    {
        $file = $_FILES['plugin'] ?? null;

        if (! is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return [t('No file was uploaded, or the upload failed.'), true];
        }
        if (strtolower((string) pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'zip') {
            return [t('Please upload a .zip archive.'), true];
        }

        try {
            // No catalog entry, but bound plugins, reachability and a frozen state still refuse it.
            $guard = MutationGuard::forUnlistedInstall(
                $this->container,
                fn () => (new DirectoryClient($this->container))->catalogResult()
            );
            $guard->assertCanStart();
            $manager->setCatalog([], $guard);
            $name = $manager->installFromFile($file['tmp_name']);
            $warning = $manager->conflictWarning($name);
            return [trim(t('Plugin "%s" installed.', $name) . ' ' . $warning), false];
        } catch (ModMenuException $e) {
            return [$e->getMessage(), true];
        }
    }

    protected function manager(): PluginManager
    {
        return new PluginManager($this->container);
    }
}
