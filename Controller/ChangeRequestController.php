<?php

namespace Kanboard\Plugin\ModMenu\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;
use Kanboard\Plugin\ModMenu\Exception\ModMenuException;
use Kanboard\Plugin\ModMenu\Model\BatchReport;
use Kanboard\Plugin\ModMenu\Model\ChangeRequests;
use Kanboard\Plugin\ModMenu\Model\DirectoryClient;
use Kanboard\Plugin\ModMenu\Model\McpTools;
use Kanboard\Plugin\ModMenu\Model\MutationGuard;
use Kanboard\Plugin\ModMenu\Model\PluginManager;

/**
 * Review of a change request filed over MCP. An administrator's approval runs
 * the same batch as "Install or update selected", in this web request.
 */
class ChangeRequestController extends BaseController
{
    protected function manager(): PluginManager
    {
        return new PluginManager($this->container);
    }

    /** One fetch of every source with its freshness fields (DirectoryClient::catalogResult()). */
    protected function catalogResult(): array
    {
        return (new DirectoryClient($this->container))->catalogResult();
    }

    public function show()
    {
        $this->requireAdmin();
        $request = $this->find((string) $this->request->getStringParam('request_id'));
        $review = $request['state'] === 'pending' ? $this->review($request, $this->manager()) : null;
        $plan = $review['plan'] ?? null;

        $this->response->html($this->helper->layout->config('ModMenu:settings/request', [
            'title' => t('ModMenu'),
            'tab' => 'installed',
            'request' => $request,
            'rows' => $plan === null ? $request['rows'] : McpTools::displayRows($plan['rows']),
            'plan' => $plan,
            'hosts' => array_map(
                static fn ($url): string => strtolower((string) (parse_url((string) $url, PHP_URL_HOST) ?: '?')),
                array_column($plan['rows'] ?? [], 'download', 'plugin')
            ),
            'changed' => $plan !== null && ! hash_equals($request['digest'], $plan['digest']),
            'problem' => $review['problem'] ?? '',
            'self_name' => PluginManager::SELF,
        ]));
    }

    public function approve()
    {
        $id = $this->decide();
        $requests = new ChangeRequests($this->container);
        $request = $this->find($id);
        $manager = $this->manager();
        // Loaded now: once ModMenu has replaced itself, new classes would come from the new version.
        $report = new BatchReport();

        try {
            $recovered = $this->recover($manager);
            if ($request['state'] !== 'pending') {
                throw new ModMenuException(t('This request is no longer waiting for approval.'));
            }
            ['plan' => $plan, 'problem' => $problem, 'catalog' => $catalog, 'guard' => $guard] = $this->review($request, $manager);
            if ($problem !== '') {
                throw new ModMenuException($problem);
            }
            $digest = $this->request->getRawValue('plan_digest');
            if (! is_string($digest) || ! hash_equals($plan['digest'], $digest)) {
                throw new ModMenuException(t('The plan changed since you opened this page. Review it again.'));
            }
            $rows = McpTools::displayRows($plan['rows']);
            $user = $this->userSession->getUsername();
            $requests->start($id, $rows, (int) $this->userSession->getId(), $user);
        } catch (ModMenuException $e) {
            $this->flash->failure($e->getMessage());
            $this->backToRequest($id);
            return;
        }

        $this->logger->notice(sprintf('ModMenu: request %s by %s approved by %s: %s', $id, $request['requested_by'], $user, self::summary($rows)));
        try {
            $result = $manager->applySelected($request['names'], $catalog, $guard, $digest);
        } catch (\Throwable $e) {
            $refused = $e instanceof ModMenuException;
            $requests->finish($id, [], $refused ? BatchReport::plain($e->getMessage()) : 'The change stopped unexpectedly. Check the versions on Installed.');
            if (! $refused) {
                throw $e;
            }
            $this->flash->failure($e->getMessage());
            $this->backToRequest($id);
            return;
        }

        $results = $report->rows($result);
        $requests->finish($id, $results);
        $this->logger->notice(sprintf('ModMenu: request %s finished: %s', $id, implode(', ', array_map(
            static fn (array $row) => $row['plugin'] . ' ' . $row['outcome'],
            $results
        ))));

        $message = trim($report->text($result) . ' ' . $recovered);
        // Core renders one flash (success wins): anything not done makes the whole report a failure.
        $result['skipped'] === [] && $result['failed'] === [] ? $this->flash->success($message) : $this->flash->failure($message);
        if (in_array(PluginManager::SELF, $result['updated'], true)) {
            $this->response->redirect($this->helper->url->to('ModMenuController', 'show', ['plugin' => 'ModMenu']));
            return;
        }
        $this->backToRequest($id);
    }

    public function decline()
    {
        $id = $this->decide();
        $this->find($id);
        try {
            $request = (new ChangeRequests($this->container))->decline($id, (int) $this->userSession->getId(), $this->userSession->getUsername());
            $this->logger->notice(sprintf('ModMenu: request %s by %s declined by %s', $id, $request['requested_by'], $request['decided_by']));
            $this->flash->success(t('Request declined. Nothing was changed.'));
        } catch (ModMenuException $e) {
            $this->flash->failure($e->getMessage());
        }
        $this->backToRequest($id);
    }

    private function requireAdmin(): void
    {
        if (! $this->userSession->isAdmin()) {
            throw new AccessForbiddenException();
        }
    }

    /** The checks every decision starts with; returns the posted request id. */
    private function decide(): string
    {
        $this->requireAdmin();
        if (! $this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
        $id = $this->request->getRawValue('request_id');
        return is_string($id) ? $id : '';
    }

    private function find(string $id): array
    {
        return (new ChangeRequests($this->container))->get($id) ?? throw new PageNotFoundException();
    }

    /**
     * What approving the request would do now, from one fetch. 'problem' (HTML-safe) says why it can't run.
     *
     * @return array{plan: ?array, problem: string, catalog: array, guard: MutationGuard}
     */
    private function review(array $request, PluginManager $manager): array
    {
        $fetched = $this->catalogResult();
        $guard = new MutationGuard($this->container, $fetched);
        $plan = null;
        $problem = '';
        try {
            $plan = $manager->selectionPlan($request['names'], $fetched['plugins']);
            if (! $manager->isConfigured()) {
                throw new ModMenuException($manager->notConfiguredReason());
            }
            $guard->assertCanStart();
            if (! $plan['runnable']) {
                throw new ModMenuException(t('This request cannot run as it stands. Resolve the notes below in ModMenu, or decline it.'));
            }
        } catch (ModMenuException $e) {
            $problem = $e->getMessage();
        }
        return ['plan' => $plan, 'problem' => $problem, 'catalog' => $fetched['plugins'], 'guard' => $guard];
    }

    /** Finish or undo an interrupted change first, as every ModMenu change does. Returns its notices. */
    private function recover(PluginManager $manager): string
    {
        $messages = implode(' ', $manager->recoverInterrupted($recovery));
        if (($recovery['status'] ?? 'complete') !== 'complete') {
            throw new ModMenuException($messages);
        }
        return $messages;
    }

    private static function summary(array $rows): string
    {
        return implode(', ', array_map(static fn (array $row) => "{$row['action']} {$row['plugin']} {$row['to']}", $rows));
    }

    private function backToRequest(string $id): void
    {
        $this->response->redirect($this->helper->url->to('ChangeRequestController', 'show', ['plugin' => 'ModMenu', 'request_id' => $id]));
    }
}
