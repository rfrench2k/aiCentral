<?php
/**
 * AI Central Admin - Usage Analysis
 * What AI costs and how much it is used: billed, Claude CLI (not billed) and the models on this server
 */
$pageTitle = 'Usage Analysis';

$additionalCSS = '<link rel="stylesheet" href="/ai/admin/aicentral_usage.css?v=' . @filemtime(__DIR__ . '/aicentral_usage.css') . '">';
require_once $_SERVER['DOCUMENT_ROOT'] . '/ai/common/header_ai.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/ai/common/usageFilter.php';

// this page's own filters, after the time, apps and providers
$moreFilters = <<<'HTML'
<select class="form-select w-auto" id="filter-feature" aria-label="Feature"></select>
<select class="form-select w-auto" id="filter-model" aria-label="Model"></select>
<div class="dropdown">
    <button type="button" class="btn btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" id="filter-more-button">More</button>
    <div class="dropdown-menu p-3" style="width: 280px;">
        <div class="mb-3">
            <label class="form-label small fw-bold" for="filter-user">User</label>
            <select class="form-select" id="filter-user"></select>
        </div>
        <div class="mb-3">
            <label class="form-label small fw-bold" for="filter-status">Status</label>
            <select class="form-select" id="filter-status">
                <option value="success">Success</option>
                <option value="failed">Failed</option>
                <option value="">All</option></select>
        </div>
        <div class="mb-3">
            <label class="form-label small fw-bold" for="filter-cost">Cost of one request</label>
            <select class="form-select" id="filter-cost">
                <option value="">Any cost</option>
                <option value="0-0.01">Up to $0.01</option>
                <option value="0.01-0.10">$0.01 to $0.10</option>
                <option value="0.10-1.00">$0.10 to $1</option>
                <option value="1.00-10.00">$1 to $10</option>
                <option value="10.00-999">$10 and up</option></select>
        </div>
        <div class="mb-3">
            <label class="form-label small fw-bold" for="filter-tokens">Tokens in one request</label>
            <select class="form-select" id="filter-tokens">
                <option value="">Any number</option>
                <option value="0-1000">Up to 1,000</option>
                <option value="1000-10000">1,000 to 10,000</option>
                <option value="10000-100000">10,000 to 100,000</option>
                <option value="100000-999999999">100,000 and up</option></select>
        </div>
    </div>
</div>
HTML;
?>

<h1 class="text-primary mb-3">
    <i class="bi bi-bar-chart-line"></i> Usage Analysis
    <button type="button" class="btn btn-sm usage-info" data-title="Usage Analysis" data-info="See what AI costs and how much it is used.

1. Set the time, apps, providers and API, CLI or Local at the top. Every tab follows them.
2. Overview has the totals. Tap one to see what is behind it.
3. Breakdown splits the cost by app, feature, model, provider, user or day, down to the single requests.
4. Local models shows the work done on this server.

API is billed for each request, CLI is Claude on the subscription, and Local is the models on this server, free. Untick one to leave it out." aria-label="About Usage Analysis"><i class="bi bi-info-circle"></i></button>
</h1>

<div class="usage-filters bg-white rounded shadow-sm p-3 mb-4">
    <?= usageFilter_html($moreFilters) ?>

    <div class="usage-filter-buttons">
        <button type="button" class="btn btn-outline-secondary" onclick="aiUsage_exportData()" title="Export CSV" aria-label="Export CSV"><i class="bi bi-file-earmark-spreadsheet"></i></button>
        <button type="button" class="btn btn-outline-secondary" onclick="aiUsage_loadData()" title="Refresh" aria-label="Refresh"><i class="bi bi-arrow-clockwise"></i></button>
    </div>
</div>

<ul class="nav nav-tabs mb-4" id="usage-tabs" role="tablist">
    <li class="nav-item" role="presentation">
        <button class="nav-link active" id="overview-tab" type="button" role="tab" aria-controls="overview-tab-pane" aria-selected="true" aria-label="Overview">
            <i class="bi bi-graph-up"></i> <span>Overview</span>
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link" id="breakdown-tab" type="button" role="tab" aria-controls="breakdown-tab-pane" aria-selected="false" aria-label="Breakdown">
            <i class="bi bi-cash-coin"></i> <span>Breakdown</span>
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link" id="local-tab" type="button" role="tab" aria-controls="local-tab-pane" aria-selected="false" aria-label="Local models">
            <i class="bi bi-cpu"></i> <span>Local models</span>
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link" id="trends-tab" type="button" role="tab" aria-controls="trends-tab-pane" aria-selected="false" aria-label="Trends">
            <i class="bi bi-graph-up-arrow"></i> <span>Trends</span>
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link" id="outliers-tab" type="button" role="tab" aria-controls="outliers-tab-pane" aria-selected="false" aria-label="Outliers">
            <i class="bi bi-exclamation-triangle"></i> <span>Outliers</span>
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link" id="details-tab" type="button" role="tab" aria-controls="details-tab-pane" aria-selected="false" aria-label="Usage Details">
            <i class="bi bi-table"></i> <span>Usage Details</span>
        </button>
    </li>
</ul>

<div class="tab-content" id="usage-tab-content">

    <!-- Overview -->
    <div class="tab-pane active" id="overview-tab-pane" role="tabpanel" aria-labelledby="overview-tab" tabindex="0">
        <div class="row g-3 mb-4">
            <div class="col-6 col-md-4 col-xl" data-kind="api">
                <button class="usage-tile bg-white rounded shadow-sm p-3 h-100 w-100" type="button" data-open="breakdown:billed">
                    <span class="usage-tile-label">API, billed</span>
                    <strong class="usage-tile-value" id="summary-billed"></strong>
                    <span class="usage-tile-note" id="summary-billed-note"></span>
                </button>
            </div>
            <div class="col-6 col-md-4 col-xl" data-kind="cli">
                <button class="usage-tile bg-white rounded shadow-sm p-3 h-100 w-100" type="button" data-open="breakdown:cli">
                    <span class="usage-tile-label">Claude CLI, not billed</span>
                    <strong class="usage-tile-value" id="summary-cli"></strong>
                    <span class="usage-tile-note" id="summary-cli-note"></span>
                </button>
            </div>
            <div class="col-6 col-md-4 col-xl" data-kind="local">
                <button class="usage-tile bg-white rounded shadow-sm p-3 h-100 w-100" type="button" data-open="local">
                    <span class="usage-tile-label">Local models, free</span>
                    <strong class="usage-tile-value" id="summary-local"></strong>
                    <span class="usage-tile-note" id="summary-local-note"></span>
                </button>
            </div>
            <div class="col-6 col-md-4 col-xl">
                <button class="usage-tile bg-white rounded shadow-sm p-3 h-100 w-100" type="button" data-open="details">
                    <span class="usage-tile-label">Requests</span>
                    <strong class="usage-tile-value" id="summary-requests"></strong>
                    <span class="usage-tile-note" id="summary-requests-note"></span>
                </button>
            </div>
            <div class="col-6 col-md-4 col-xl">
                <button class="usage-tile bg-white rounded shadow-sm p-3 h-100 w-100" type="button" data-open="breakdown:tokens">
                    <span class="usage-tile-label">Tokens</span>
                    <strong class="usage-tile-value" id="summary-tokens"></strong>
                    <span class="usage-tile-note" id="summary-tokens-note"></span>
                </button>
            </div>
            <div class="col-6 col-md-4 col-xl">
                <button class="usage-tile bg-white rounded shadow-sm p-3 h-100 w-100" type="button" data-open="trends">
                    <span class="usage-tile-label">Average response</span>
                    <strong class="usage-tile-value" id="summary-response"></strong>
                    <span class="usage-tile-note" id="summary-response-note"></span>
                </button>
            </div>
        </div>
        <div class="row g-4">
            <div class="col-lg-6 usage-section">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-cash-coin"></i> Billed Cost Over Time <button type="button" class="btn btn-sm usage-info" data-title="Billed Cost Over Time" data-info="What the API providers charge, by app. Claude CLI and local models are not here because they are not billed." aria-label="About Billed Cost Over Time"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body"><div class="usage-chart" style="height: 280px;"><canvas id="chart-cost-overtime"></canvas></div></div>
            </div>
            </div>
            <div class="col-lg-6 usage-section">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-graph-up"></i> Requests Over Time <button type="button" class="btn btn-sm usage-info" data-title="Requests Over Time" data-info="The number of requests, all providers together." aria-label="About Requests Over Time"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body"><div class="usage-chart" style="height: 280px;"><canvas id="chart-usage-overtime"></canvas></div></div>
            </div>
            </div>
            <div class="col-lg-4 usage-section">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-building"></i> Billed Cost by Provider <button type="button" class="btn btn-sm usage-info" data-title="Billed Cost by Provider" data-info="What each API provider charges. Tap a bar to see what it was for." aria-label="About Billed Cost by Provider"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body"><div class="usage-chart" style="height: 280px;"><canvas id="chart-cost-provider"></canvas></div></div>
            </div>
            </div>
            <div class="col-lg-4 usage-section">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-app-indicator"></i> Top Apps by Requests <button type="button" class="btn btn-sm usage-info" data-title="Top Apps by Requests" data-info="The 10 apps with the most requests. Tap a bar to see its features." aria-label="About Top Apps by Requests"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body"><div class="usage-chart" style="height: 280px;"><canvas id="chart-top-programs"></canvas></div></div>
            </div>
            </div>
            <div class="col-lg-4 usage-section">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-person-fill"></i> Top Users by Requests <button type="button" class="btn btn-sm usage-info" data-title="Top Users by Requests" data-info="The 10 users with the most requests. Tap a bar to see their apps." aria-label="About Top Users by Requests"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body"><div class="usage-chart" style="height: 280px;"><canvas id="chart-top-users"></canvas></div></div>
            </div>
            </div>
        </div>
    </div>

    <!-- Breakdown -->
    <div class="tab-pane" id="breakdown-tab-pane" role="tabpanel" aria-labelledby="breakdown-tab" tabindex="0">
        <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-cash-coin"></i> Breakdown <button type="button" class="btn btn-sm usage-info" data-title="Breakdown" data-info="Pick what to show and what to split it by. The chart and the table follow.

Tap a row to go one step deeper: app, feature, model, then the requests. The browser Back button returns.

Billed: what the API providers charge.
Claude CLI: runs on the subscription. The amount is what the same requests would have cost on the API.
Local: models on this server, free." aria-label="About Breakdown"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body"><div id="explorer-all"></div></div>
            </div>
    </div>

    <!-- Local models -->
    <div class="tab-pane" id="local-tab-pane" role="tabpanel" aria-labelledby="local-tab" tabindex="0">
        <div class="row g-3 mb-4">
            <div class="col-6 col-md-4 col-xl">
                <div class="usage-tile bg-white rounded shadow-sm p-3 h-100 w-100">
                    <span class="usage-tile-label">Time worked</span>
                    <strong class="usage-tile-value" id="local-time"></strong>
                    <span class="usage-tile-note" id="local-time-note"></span>
                </div>
            </div>
            <div class="col-6 col-md-4 col-xl">
                <button class="usage-tile bg-white rounded shadow-sm p-3 h-100 w-100" type="button" data-open="local-details">
                    <span class="usage-tile-label">Local requests</span>
                    <strong class="usage-tile-value" id="local-requests"></strong>
                    <span class="usage-tile-note" id="local-requests-note"></span>
                </button>
            </div>
            <div class="col-6 col-md-4 col-xl">
                <div class="usage-tile bg-white rounded shadow-sm p-3 h-100 w-100">
                    <span class="usage-tile-label">Average per request</span>
                    <strong class="usage-tile-value" id="local-average"></strong>
                    <span class="usage-tile-note" id="local-average-note"></span>
                </div>
            </div>
            <div class="col-6 col-md-4 col-xl">
                <div class="usage-tile bg-white rounded shadow-sm p-3 h-100 w-100">
                    <span class="usage-tile-label">Share of all requests</span>
                    <strong class="usage-tile-value" id="local-share"></strong>
                    <span class="usage-tile-note" id="local-share-note"></span>
                </div>
            </div>
        </div>
        <div>
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-cpu"></i> Local Models <button type="button" class="btn btn-sm usage-info" data-title="Local Models" data-info="The models on this server: how often AI Central ran them and how long they worked.

Time worked is each request from start to finish, so it can include loading the model or waiting its turn.

Tap a row to go one step deeper." aria-label="About Local Models"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body"><div id="explorer-local"></div></div>
            </div>
        </div>
    </div>

    <!-- Trends -->
    <div class="tab-pane" id="trends-tab-pane" role="tabpanel" aria-labelledby="trends-tab" tabindex="0">
        <div class="row g-4">
            <div class="col-lg-6 usage-section">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-graph-up"></i> Average Billed Cost Trend <button type="button" class="btn btn-sm usage-info" data-title="Average Billed Cost Trend" data-info="What the API providers charged for one request, on average." aria-label="About Average Billed Cost Trend"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body"><div class="usage-chart" style="height: 250px;"><canvas id="chart-trend-cost"></canvas></div></div>
            </div>
            </div>
            <div class="col-lg-6 usage-section">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-graph-up"></i> Average Claude CLI Cost Trend <button type="button" class="btn btn-sm usage-info" data-title="Average Claude CLI Cost Trend" data-info="What one Claude CLI request would have cost on the API, on average. It is not billed." aria-label="About Average Claude CLI Cost Trend"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body"><div class="usage-chart" style="height: 250px;"><canvas id="chart-trend-cli"></canvas></div></div>
            </div>
            </div>
            <div class="col-lg-6 usage-section">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-graph-up"></i> Request Volume Trend <button type="button" class="btn btn-sm usage-info" data-title="Request Volume Trend" data-info="The number of requests." aria-label="About Request Volume Trend"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body"><div class="usage-chart" style="height: 250px;"><canvas id="chart-trend-volume"></canvas></div></div>
            </div>
            </div>
            <div class="col-lg-6 usage-section">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-graph-up"></i> Average Tokens Trend <button type="button" class="btn btn-sm usage-info" data-title="Average Tokens Trend" data-info="The average tokens in one request, in and out together." aria-label="About Average Tokens Trend"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body"><div class="usage-chart" style="height: 250px;"><canvas id="chart-trend-tokens"></canvas></div></div>
            </div>
            </div>
            <div class="col-lg-6 usage-section">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-graph-up"></i> Average Response Time Trend <button type="button" class="btn btn-sm usage-info" data-title="Average Response Time Trend" data-info="How long one request took on average, in seconds." aria-label="About Average Response Time Trend"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body"><div class="usage-chart" style="height: 250px;"><canvas id="chart-trend-response"></canvas></div></div>
            </div>
            </div>
        </div>
    </div>

    <!-- Outliers -->
    <div class="tab-pane" id="outliers-tab-pane" role="tabpanel" aria-labelledby="outliers-tab" tabindex="0">
        <div class="row g-4">
            <div class="col-lg-6 usage-section">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-currency-dollar"></i> Most Expensive Billed Requests <button type="button" class="btn btn-sm usage-info" data-title="Most Expensive Billed Requests" data-info="The 10 single requests the API providers charged the most for. Tap one to see it." aria-label="About Most Expensive Billed Requests"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body p-0"><div id="outliers-expensive-requests"></div></div>
            </div>
            </div>
            <div class="col-lg-6 usage-section">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-currency-dollar"></i> Most Expensive Claude CLI Requests <button type="button" class="btn btn-sm usage-info" data-title="Most Expensive Claude CLI Requests" data-info="The 10 single requests that would have cost the most on the API. They are not billed. Tap one to see it." aria-label="About Most Expensive Claude CLI Requests"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body p-0"><div id="outliers-expensive-cli"></div></div>
            </div>
            </div>
            <div class="col-lg-6 usage-section">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-cash-coin"></i> Highest Average Cost (Users) <button type="button" class="btn btn-sm usage-info" data-title="Highest Average Cost (Users)" data-info="Users with 3 or more requests. Claude CLI amounts are included." aria-label="About Highest Average Cost (Users)"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body p-0"><div id="outliers-high-cost-users"></div></div>
            </div>
            </div>
            <div class="col-lg-6 usage-section">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-lightning"></i> Highest Token Requests <button type="button" class="btn btn-sm usage-info" data-title="Highest Token Requests" data-info="The 10 single requests with the most tokens. Tap one to see it." aria-label="About Highest Token Requests"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body p-0"><div id="outliers-high-token-requests"></div></div>
            </div>
            </div>
            <div class="col-lg-6 usage-section">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-lightning-fill"></i> Highest Average Tokens (Users) <button type="button" class="btn btn-sm usage-info" data-title="Highest Average Tokens (Users)" data-info="Users with 3 or more requests." aria-label="About Highest Average Tokens (Users)"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body p-0"><div id="outliers-high-tokens-users"></div></div>
            </div>
            </div>
            <div class="col-lg-6 usage-section">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-hourglass-split"></i> Slowest Requests <button type="button" class="btn btn-sm usage-info" data-title="Slowest Requests" data-info="The 10 single requests that took longest. Tap one to see it." aria-label="About Slowest Requests"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body p-0"><div id="outliers-slow-requests"></div></div>
            </div>
            </div>
            <div class="col-lg-6 usage-section">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-clock-fill"></i> Slowest Average Response (Users) <button type="button" class="btn btn-sm usage-info" data-title="Slowest Average Response (Users)" data-info="Users with 3 or more requests." aria-label="About Slowest Average Response (Users)"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body p-0"><div id="outliers-slow-users"></div></div>
            </div>
            </div>
        </div>
    </div>

    <!-- Usage Details -->
    <div class="tab-pane" id="details-tab-pane" role="tabpanel" aria-labelledby="details-tab" tabindex="0">
        <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0"><i class="bi bi-table"></i> Usage Details <span class="usage-sub" id="usage-count"></span> <button type="button" class="btn btn-sm usage-info" data-title="Usage Details" data-info="Every request the filters leave in, newest first. Tap one to see its prompt, answer and cost.

The crossed arrows run the same prompt on other models." aria-label="About Usage Details"><i class="bi bi-info-circle"></i></button></h5>
                </div>
                <div class="card-body p-0">
                <table class="table table-hover mb-0 usage-table" id="usage-table">
                    <thead class="table-light">
                        <tr>
                            <th>Feature</th>
                            <th>Time</th>
                            <th>Model</th>
                            <th>User</th>
                            <th class="text-end">Tokens</th>
                            <th class="text-end">Tools</th>
                            <th class="text-end">Cost</th>
                            <th class="text-end">Response</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody id="usage-table-body"></tbody>
                </table>
                <nav class="p-3" aria-label="Usage pagination">
                    <ul class="pagination pagination-sm flex-wrap mb-0" id="pagination"></ul>
                </nav></div>
            </div>
    </div>

</div>

<!-- Detail Modal -->
<div class="modal fade" id="detailModal" tabindex="-1">
    <div class="modal-dialog modal-xl">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">
                    <i class="bi bi-info-circle"></i> Request Details
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row mb-3">
                    <div class="col-md-6">
                        <h6 class="text-muted">Request Information</h6>
                        <table class="table table-sm table-borderless">
                            <tr>
                                <td class="text-muted" style="width: 150px;">Request ID:</td>
                                <td id="detail-usage-id" class="fw-bold">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted">Timestamp:</td>
                                <td id="detail-timestamp">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted">User:</td>
                                <td id="detail-user">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted">App:</td>
                                <td id="detail-program">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted">Feature:</td>
                                <td id="detail-feature">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted">Page URL:</td>
                                <td id="detail-page-url" class="small">-</td>
                            </tr>
                        </table>
                    </div>
                    <div class="col-md-6">
                        <h6 class="text-muted">Model & Performance</h6>
                        <table class="table table-sm table-borderless">
                            <tr>
                                <td class="text-muted" style="width: 150px;">Provider:</td>
                                <td id="detail-provider">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted">Model:</td>
                                <td id="detail-model">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted">Input Tokens:</td>
                                <td id="detail-input-tokens">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted">Output Tokens:</td>
                                <td id="detail-output-tokens">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted">Total Tokens:</td>
                                <td id="detail-total-tokens" class="fw-bold">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted">Cache Tokens:</td>
                                <td id="detail-cache-tokens">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted">Response Time:</td>
                                <td id="detail-response-time">-</td>
                            </tr>
                        </table>
                    </div>
                </div>

                <div class="row mb-3">
                    <div class="col-md-6">
                        <h6 class="text-muted">Cost Breakdown</h6>
                        <table class="table table-sm table-borderless">
                            <tr>
                                <td class="text-muted" style="width: 150px;">Input Cost:</td>
                                <td id="detail-input-cost">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted">Output Cost:</td>
                                <td id="detail-output-cost">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted">Tool Calls:</td>
                                <td id="detail-tool-calls">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted">Tool Cost:</td>
                                <td id="detail-tool-cost">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted fw-bold">Total Cost:</td>
                                <td id="detail-total-cost" class="fw-bold text-success">-</td>
                            </tr>
                        </table>
                    </div>
                    <div class="col-md-6">
                        <h6 class="text-muted">Status & Key</h6>
                        <table class="table table-sm table-borderless">
                            <tr>
                                <td class="text-muted" style="width: 150px;">Status:</td>
                                <td id="detail-status">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted">Key Type:</td>
                                <td id="detail-key-type">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted">Run ID:</td>
                                <td id="detail-run-id" class="small">-</td>
                            </tr>
                        </table>
                    </div>
                </div>

                <div class="mb-3" id="detail-error-section" style="display: none;">
                    <h6 class="text-danger">Error Message</h6>
                    <div class="alert alert-danger" id="detail-error-message"></div>
                </div>

                <div class="mb-3">
                    <h6 class="text-muted">
                        Raw API Request (Full Prompt to AI)
                        <button class="btn btn-sm btn-outline-secondary float-end" onclick="aiUsage_copyToClipboard('detail-prompt-to-ai')">
                            <i class="bi bi-clipboard"></i> Copy
                        </button>
                    </h6>
                    <pre class="bg-light p-3 rounded" id="detail-prompt-to-ai" style="max-height: 300px; overflow-y: auto; white-space: pre-wrap; font-size: 0.85em;">-</pre>
                </div>

                <div class="mb-3">
                    <h6 class="text-success">
                        Complete AI Response (Raw)
                        <button class="btn btn-sm btn-outline-secondary float-end" onclick="aiUsage_copyToClipboard('detail-complete-response')">
                            <i class="bi bi-clipboard"></i> Copy
                        </button>
                    </h6>
                    <pre class="bg-light p-3 rounded" id="detail-complete-response" style="max-height: 400px; overflow-y: auto; white-space: pre-wrap; font-size: 0.85em;">-</pre>
                </div>

                <div class="mb-3">
                    <h6 class="text-muted">
                        Prompt / Input
                        <button class="btn btn-sm btn-outline-secondary float-end" onclick="aiUsage_copyToClipboard('detail-prompt')">
                            <i class="bi bi-clipboard"></i> Copy
                        </button>
                    </h6>
                    <pre class="bg-light p-3 rounded" id="detail-prompt" style="max-height: 200px; overflow-y: auto; white-space: pre-wrap;">-</pre>
                </div>

                <div class="mb-3">
                    <h6 class="text-muted">
                        Response / Output
                        <button class="btn btn-sm btn-outline-secondary float-end" onclick="aiUsage_copyToClipboard('detail-response')">
                            <i class="bi bi-clipboard"></i> Copy
                        </button>
                    </h6>
                    <pre class="bg-light p-3 rounded" id="detail-response" style="max-height: 200px; overflow-y: auto; white-space: pre-wrap;">-</pre>
                </div>

                <div class="mb-3" id="detail-metadata-section" style="display: none;">
                    <h6 class="text-muted">Request Metadata (JSON)</h6>
                    <pre class="bg-light p-3 rounded" id="detail-metadata" style="max-height: 150px; overflow-y: auto; white-space: pre-wrap;">-</pre>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script src="/ai/admin/aicentral_usage.js?v=<?= @filemtime(__DIR__ . '/aicentral_usage.js') ?>"></script>

<?php require_once $_SERVER['DOCUMENT_ROOT'] . '/ai/common/footer.html'; ?>
