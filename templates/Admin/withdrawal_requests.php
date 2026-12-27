<?php
/**
 * Withdrawal requests awaiting manual admin review.
 *
 * @var \App\View\AppView $this
 * @var \Cake\Datasource\Paging\PaginatedResultSet<\App\Model\Entity\WithdrawalRequest> $requests
 * @var string $status
 */

$this->assign('title', 'Withdrawal requests');
$csrfToken = (string)$this->getRequest()->getAttribute('csrfToken');
?>
<div class="content-header">
    <div class="container-fluid">
        <div class="d-flex justify-content-between align-items-center flex-wrap" style="gap:.6rem;">
            <div>
                <span class="eyebrow">Wallet audit</span>
                <h1 style="font-size:1.5rem;margin:.35rem 0 0;">Withdrawal requests</h1>
            </div>
            <a class="btn-arena is-muted" href="<?= $this->Url->build(['controller' => 'Admin', 'action' => 'wallet']) ?>">
                <i class="fa fa-arrow-left"></i> Back to wallet audit
            </a>
        </div>
    </div>
</div>

<div class="container-fluid">
    <div class="row">
        <div class="col-xl-9">
            <div class="card">
                <div class="card-header">
                    <h3 class="card-title"><?= ucfirst($status === '' ? 'all' : $status) ?> requests</h3>
                </div>
                <div class="card-body p-0">
                    <?php if ($requests->count() === 0) : ?>
                        <p class="muted" style="padding:1.2rem;">No <?= h($status === '' ? 'withdrawal' : $status) ?> requests.</p>
                    <?php else : ?>
                        <div class="table-responsive">
                            <table class="table mb-0">
                                <thead>
                                <tr>
                                    <th>Player / date</th>
                                    <th>Amount reserved</th>
                                    <th>Payout destination</th>
                                    <th>Status</th>
                                    <th>Admin action</th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($requests as $request) : ?>
                                    <?php
                                    $requestStatus = (string)$request->get('status');
                                    $statusClass = match ($requestStatus) {
                                        'paid' => 'is-live',
                                        'rejected' => 'is-done',
                                        default => 'is-open',
                                    };
                                    ?>
                                    <tr>
                                        <td>
                                            <strong><?= h((string)($request->get('user')['username'] ?? 'Player')) ?></strong>
                                            <div class="tiny muted"><?= h((string)($request->get('created_at')?->format('d M, Y H:i') ?? '')) ?></div>
                                        </td>
                                        <td class="mono">
                                            ₹<?= number_format((float)$request->get('amount'), 2) ?>
                                            <div class="tiny muted">
                                                Deposit ₹<?= number_format((float)$request->get('deposit_amount'), 2) ?>
                                                · Winnings ₹<?= number_format((float)$request->get('winnings_amount'), 2) ?>
                                            </div>
                                        </td>
                                        <td class="tiny">
                                            <?php if ($request->get('payout_method') === 'upi') : ?>
                                                <strong>UPI</strong><br>
                                                <?= h((string)$request->get('upi_id')) ?>
                                            <?php else : ?>
                                                <strong>Bank transfer</strong><br>
                                                <?= h((string)$request->get('account_holder')) ?><br>
                                                A/C <?= h((string)$request->get('account_number')) ?><br>
                                                IFSC <?= h((string)$request->get('ifsc_code')) ?>
                                            <?php endif; ?>
                                            <?php if ($request->get('payout_reference')) : ?>
                                                <div class="muted mt-1">
                                                    Payout ref: <?= h((string)$request->get('payout_reference')) ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="pill <?= $statusClass ?>"><?= h(ucfirst($requestStatus)) ?></span>
                                        </td>
                                        <td>
                                            <?php if ($request->isPending()) : ?>
                                                <form action="<?= $this->Url->build(['controller' => 'Admin', 'action' => 'processWithdrawal']) ?>" method="post">
                                                    <input type="hidden" name="request_id" value="<?= (int)$request->get('id') ?>">
                                                    <input type="hidden" name="_csrfToken" value="<?= h($csrfToken) ?>">
                                                    <input type="hidden" name="action" value="paid">
                                                    <input class="form-control mb-1" type="text" name="payout_reference" maxlength="100" placeholder="Payout reference (optional)">
                                                    <button type="submit" class="btn-arena is-ghost mb-1" onclick="return confirm('Confirm that this payout was sent to the player?')">
                                                        Mark paid
                                                    </button>
                                                </form>
                                                <form action="<?= $this->Url->build(['controller' => 'Admin', 'action' => 'processWithdrawal']) ?>" method="post">
                                                    <input type="hidden" name="request_id" value="<?= (int)$request->get('id') ?>">
                                                    <input type="hidden" name="_csrfToken" value="<?= h($csrfToken) ?>">
                                                    <input type="hidden" name="action" value="reject">
                                                    <button type="submit" class="btn-arena is-ghost" onclick="return confirm('Reject this request and return the reserved funds?')">
                                                        Reject and refund
                                                    </button>
                                                </form>
                                            <?php elseif ($request->isPaid()) : ?>
                                                <span class="tiny muted">
                                                    Processed <?= h((string)($request->get('processed_at')?->format('d M, Y H:i') ?? '')) ?>
                                                </span>
                                            <?php else : ?>
                                                <span class="tiny muted">
                                                    Rejected <?= h((string)($request->get('processed_at')?->format('d M, Y H:i') ?? '')) ?>
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="col-xl-3">
            <div class="card surface surface-pad">
                <h3 style="margin:0 0 .9rem;font-size:1.05rem;">Filter</h3>
                <div class="d-flex flex-wrap" style="gap:.4rem;">
                    <?php foreach (['pending' => 'Pending', 'paid' => 'Paid', 'rejected' => 'Rejected', '' => 'All'] as $filter => $label) : ?>
                        <a class="btn-arena is-ghost<?= $status === $filter ? ' is-active' : '' ?>"
                           href="<?= $this->Url->build(['action' => 'withdrawalRequests', '?' => ['status' => $filter]]) ?>">
                            <?= h($label) ?>
                        </a>
                    <?php endforeach; ?>
                </div>
                <p class="tiny muted mt-3 mb-0">
                    Mark a request paid only after sending the payout outside Chess Arena. Rejection returns the reserved
                    funds to the player's original deposit and winnings balances.
                </p>
            </div>
        </div>
    </div>
</div>
