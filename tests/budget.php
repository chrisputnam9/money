<?php
namespace MCPI;

require_once __DIR__ . '/../app/code/core/abstract.php';
require_once __DIR__ . '/../app/code/core/model/abstract.php';
require_once __DIR__ . '/../app/code/core/model/dbo.php';
require_once __DIR__ . '/../app/code/budget/model.php';

class Test_Budget_Model extends Budget_Model
{
    public function __construct()
    {
        // Test the display values without connecting to the database.
    }

    public function check($limit, $spending, $percentage, $status)
    {
        $budget = $this->finalizeBudgeted([
            'limit' => $limit,
            'spending' => $spending,
            'year_spending' => $spending,
            'month_spending' => $spending,
        ]);

        if (!isset($budget['remaining_percentage'])
            || $budget['remaining_percentage'] != $percentage
            || $budget['status'] !== $status
            || $budget['remaining'] != $limit - $spending)
            throw new \Exception("Unexpected budget bar for limit $limit and spending $spending");
    }
}

$model = new Test_Budget_Model();
$model->check(-100, -150, 50, 'success');
$model->check(-100, -125, 25, 'warning');
$model->check(-100, -100, 0, 'danger');
$model->check(-100, -80, 0, 'danger');
$model->check(-100, -250, 100, 'success');
$model->check(0, 0, 0, 'danger');
$model->check(100, 75, 25, 'warning');
$model->check(100, -50, 100, 'success');
$model->check(100, 120, 0, 'danger');
