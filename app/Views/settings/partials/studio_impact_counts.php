<dl class="workspace-counts operational-counts">
    <div>
        <dt><?= esc(lang('DoctorScheduleSettings.totalFutureVisits')) ?></dt>
        <dd><?= (int) $report['total_future_visits'] ?></dd>
    </div>
    <div>
        <dt><?= esc(lang('DoctorScheduleSettings.beforeStatus')) ?></dt>
        <dd><?= (int) $report['before_conflicts_count'] ?></dd>
    </div>
    <div>
        <dt><?= esc(lang('DoctorScheduleSettings.afterStatus')) ?></dt>
        <dd><?= (int) $report['after_conflicts_count'] ?></dd>
    </div>
</dl>
