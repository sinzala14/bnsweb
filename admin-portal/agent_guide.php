<?php
/**
 * Admin Console & Agent Portal — Complete Agents Operations & App Guide.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
admin_require_login(true); // Accessible to both Admins and Agents

$pdo = admin_db();
$agentApkUrl = 'https://boigrify.store/downloads/busnstay-agent.apk';
try {
    $val = $pdo->query("SELECT value FROM system_settings WHERE key = 'agent_app_download_url'")->fetchColumn();
    if ($val) {
        $agentApkUrl = trim((string) $val);
    }
} catch (Throwable $e) {
    // fallback default
}

$pageTitle = 'busNstay | Agents Guide';
$active = 'agent_guide';
require __DIR__ . '/includes/layout_top.php';
?>

<style>
  .guide-header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
    flex-wrap: wrap;
    margin-bottom: 22px;
  }
  .guide-header h1 {
    margin: 0 0 6px;
    font-size: 26px;
    color: var(--blue-dark);
  }
  .guide-header p {
    margin: 0;
    color: var(--muted);
    font-size: 14px;
  }
  .guide-actions {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
  }
  .guide-btn {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 10px 16px;
    border-radius: 12px;
    font-size: 13.5px;
    font-weight: 700;
    text-decoration: none;
    background: var(--orange);
    color: #fff;
    box-shadow: 0 4px 12px rgba(249, 115, 22, 0.28);
  }
  .guide-btn.secondary {
    background: var(--white);
    color: var(--blue-dark);
    border: 1px solid var(--line);
    box-shadow: none;
  }
  .guide-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(310px, 1fr));
    gap: 18px;
    margin-bottom: 18px;
  }
  .guide-card {
    background: var(--white);
    border: 1px solid var(--line);
    border-radius: var(--radius);
    padding: 22px;
    box-shadow: 0 2px 10px rgba(11, 37, 69, 0.04);
    margin-bottom: 18px;
  }
  .guide-grid .guide-card {
    margin-bottom: 0;
  }
  .guide-card h2 {
    margin: 0 0 12px;
    font-size: 18px;
    color: var(--blue-dark);
    display: flex;
    align-items: center;
    gap: 10px;
  }
  .guide-num {
    width: 28px;
    height: 28px;
    border-radius: 9px;
    background: var(--orange-soft);
    color: var(--orange-dark);
    font-size: 13px;
    font-weight: 800;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }
  .guide-card h3 {
    margin: 14px 0 6px;
    font-size: 14.5px;
    color: var(--blue-dark);
  }
  .guide-list {
    margin: 0;
    padding-left: 18px;
    color: var(--ink);
    font-size: 14px;
    line-height: 1.6;
  }
  .guide-list li {
    margin-bottom: 6px;
  }
  .guide-pill-row {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 10px;
  }
  .guide-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    border-radius: 999px;
    font-size: 12.5px;
    font-weight: 700;
    background: var(--blue-soft);
    color: var(--blue);
  }
  .guide-pill.orange {
    background: var(--orange-soft);
    color: var(--orange-dark);
  }
  .guide-pill.green {
    background: #DCFCE7;
    color: var(--green);
  }
  .guide-callout {
    background: var(--orange-soft);
    border-left: 4px solid var(--orange);
    border-radius: 10px;
    padding: 12px 14px;
    font-size: 13.5px;
    color: #9A3412;
    margin-top: 12px;
  }
  .guide-table-wrap {
    overflow-x: auto;
  }
  .guide-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 13.5px;
  }
  .guide-table th,
  .guide-table td {
    text-align: left;
    padding: 11px 12px;
    border-bottom: 1px solid var(--line);
  }
  .guide-table th {
    background: var(--cream);
    color: var(--blue-dark);
    font-weight: 700;
  }
</style>

<div class="guide-header">
  <div>
    <h1>Agents Operations &amp; App Guide</h1>
    <p>How Stop Delivery Agents are onboarded, dispatched in round-robin circles, and handle orders in the busNstay Agent App.</p>
  </div>
  <div class="guide-actions">
    <?php if (!admin_is_agent()): ?>
      <a href="agent_duty.php" class="guide-btn">Manage Agents on Duty</a>
    <?php endif; ?>
    <a href="approve_order.php" class="guide-btn secondary">Payment Approvals</a>
    <a href="<?= htmlspecialchars($agentApkUrl) ?>" class="guide-btn secondary" target="_blank" rel="noopener">Download Agent APK</a>
  </div>
</div>

<!-- 1. Overview -->
<section class="guide-card">
  <h2><span class="guide-num">1</span> How Stop-Linked Round-Robin Dispatch Works</h2>
  <ul class="guide-list">
    <li>Every delivery agent is linked to a specific <strong>Bus Stop</strong> (e.g., <em>Monze</em>, <em>Choma</em>, <em>Mazabuka</em>) and receives a per-stop <strong>Agent Number</strong> (<code>#1</code>, <code>#2</code>, <code>#3</code>, &hellip;).</li>
    <li>Each agent gets a unique <strong>4&ndash;8 digit Personal Key (Employee PIN)</strong> used to sign in to the <strong>busNstay Agent App</strong> and to approve customer payments.</li>
    <li>When an order is approved, the system automatically assigns it to the next <strong>On-Duty</strong> agent at that stop using strict lowest-number round-robin:
      <ul>
        <li>In each circle, every on-duty agent at that stop handles <strong>1 checkout</strong> (<code>0/1 &rarr; 1/1</code>), starting from <code>#1</code>, then <code>#2</code>, then <code>#3</code>.</li>
        <li>Once all on-duty agents at that stop have handled 1 checkout, everyone resets to <code>0/1</code> and the circle restarts from the lowest number.</li>
        <li>Orders placed together in the <strong>same checkout</strong> from multiple restaurants at the same stop are assigned to the <strong>same agent</strong>.</li>
      </ul>
    </li>
    <li>The assigned agent receives an instant <strong>Firebase push notification</strong> and sees the order under their <strong>Deliveries</strong> tab.</li>
  </ul>
</section>

<!-- 2. Admin Onboarding & Management -->
<div class="guide-grid">
  <section class="guide-card">
    <h2><span class="guide-num">2</span> Admin Setup &amp; Onboarding</h2>
    <h3>Step A &mdash; Approval Email &amp; App Link</h3>
    <ul class="guide-list">
      <li>Open <strong>Agents on Duty</strong> and set the <strong>Approval Code Email</strong>.</li>
      <li>Confirm the <strong>Agent App Download URL</strong> so 1-tap WhatsApp and Email invites always share the latest APK.</li>
    </ul>
    <div class="guide-callout">
      <strong>Important:</strong> If the Approval Code Email is left blank, customer web checkout is paused until an email is configured.
    </div>

    <h3>Step B &mdash; Create a New Stop Agent</h3>
    <ul class="guide-list">
      <li>Fill in <strong>Full Name</strong>, <strong>Email</strong>, <strong>WhatsApp Phone</strong>, and <strong>Assigned Bus Stop</strong>.</li>
      <li>Leave <strong>Stop Agent Number</strong> blank to auto-assign the lowest free number (<code>#1</code>, <code>#2</code>, &hellip;).</li>
      <li>Leave <strong>Personal Key</strong> blank to auto-generate a unique 6-digit PIN.</li>
      <li>Click <strong>Create Agent</strong>, then tap <strong>Share App &amp; Key on WhatsApp</strong> (or Email Invite) to onboard them in one tap.</li>
    </ul>
  </section>

  <section class="guide-card">
    <h2><span class="guide-num">3</span> Managing Duty &amp; Leave Requests</h2>
    <ul class="guide-list">
      <li><strong>Regenerate Personal Key:</strong> Issue a new 4&ndash;8 digit PIN anytime and immediately share it via WhatsApp.</li>
      <li><strong>Update WhatsApp / Phone:</strong> Keep agent contact details current for travelers tracking their orders.</li>
      <li><strong>Approve / Reject Off-Duty Requests:</strong>
        <ul>
          <li>Agents request Off-Duty or Sick Leave from the app with a reason.</li>
          <li><strong>Approve</strong> switches them to <strong>OFF DUTY</strong> so they stop receiving stop orders.</li>
          <li><strong>Reject</strong> keeps them <strong>ON DUTY</strong> and displays your optional Admin note in their app.</li>
        </ul>
      </li>
      <li><strong>Return to On Duty:</strong> When an off-duty agent is ready to work again, toggle them back <strong>ON DUTY</strong> in <strong>Agents on Duty</strong>.</li>
    </ul>
  </section>
</div>

<!-- 4. Agent App Workflow -->
<section class="guide-card">
  <h2><span class="guide-num">4</span> Using the busNstay Agent App (Step-by-Step)</h2>
  <div class="guide-grid" style="margin-top:10px;margin-bottom:0;">
    <div>
      <h3>1. Sign In &amp; Navigation</h3>
      <ul class="guide-list">
        <li>Install the APK, allow <strong>Notifications</strong>, and sign in with your <strong>4&ndash;8 digit Personal Key</strong>.</li>
        <li>Your session stays saved on the device.</li>
        <li>Bottom tabs:
          <ul>
            <li><strong>Deliveries</strong> &mdash; Active orders assigned to you.</li>
            <li><strong>History</strong> &mdash; Delivered &amp; failed past orders.</li>
            <li><strong>Duty &amp; Leave</strong> &mdash; Your stop badge (<code>#1</code>), circle status (<code>0/1</code> or <code>1/1</code>), and Off-Duty requests.</li>
          </ul>
        </li>
      </ul>
    </div>
    <div>
      <h3>2. Live Meal Tracking &amp; Delivery</h3>
      <ul class="guide-list">
        <li>Tap an order to view <strong>Customer Name</strong>, <strong>Phone</strong> (tap to copy), <strong>Bus Name &amp; Seat Number</strong>, and <strong>ETA</strong>.</li>
        <li>Update meal progress on behalf of the restaurant:</li>
      </ul>
      <div class="guide-pill-row">
        <span class="guide-pill orange">1. Cooking</span>
        <span class="guide-pill">2. Meal Ready</span>
        <span class="guide-pill green">3. Out for Delivery</span>
      </div>
      <ul class="guide-list" style="margin-top:10px;">
        <li>Toggle any sold-out item as <strong>Unavailable</strong> so it is logged accurately.</li>
        <li>When the bus arrives, tap <strong>Mark Delivered</strong> (or <strong>Delivery Failed</strong> with a required reason if pickup failed).</li>
      </ul>
    </div>
  </div>
</section>

<!-- 5. Troubleshooting -->
<section class="guide-card">
  <h2><span class="guide-num">5</span> Quick Troubleshooting</h2>
  <div class="guide-table-wrap">
    <table class="guide-table">
      <thead>
        <tr>
          <th>Issue</th>
          <th>How to Resolve</th>
        </tr>
      </thead>
      <tbody>
        <tr>
          <td><strong>Agent not receiving push alerts</strong></td>
          <td>Confirm Android notifications are enabled for the Agent App and the agent's status is <strong>ON DUTY</strong> in the <em>Duty &amp; Leave</em> tab.</td>
        </tr>
        <tr>
          <td><strong>Invalid Personal Key on sign-in</strong></td>
          <td>Verify or regenerate the 4&ndash;8 digit Personal Key in <strong>Agents on Duty</strong> and confirm the user account is not frozen.</td>
        </tr>
        <tr>
          <td><strong>Web customers cannot check out</strong></td>
          <td>Ensure a valid <strong>Approval Code Email</strong> is saved at the top of <strong>Agents on Duty</strong>.</td>
        </tr>
        <tr>
          <td><strong>No agent assigned to an order</strong></td>
          <td>Confirm at least one agent is assigned to that bus stop and marked <strong>ON DUTY</strong>.</td>
        </tr>
        <tr>
          <td><strong>Problem with an order or app</strong></td>
          <td>Agents can use the in-app <strong>Report</strong> button to send an issue directly to the Admin Portal <strong>Reports</strong> page.</td>
        </tr>
      </tbody>
    </table>
  </div>
</section>

<?php require __DIR__ . '/includes/layout_bottom.php'; ?>
