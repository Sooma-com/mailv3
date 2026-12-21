window.rcmail && rcmail.addEventListener('init', function () {
    if (rcmail.env.action !== 'plugin.password_recovery' && rcmail.env.action !== 'plugin.password_recovery_save') return;
    rcmail.register_command('plugin.password_recovery_save', function () {
        var form = rcmail.gui_objects.passwordrecoveryform;
        if (!form) return;
        if (form.reportValidity && !form.reportValidity()) return;
        rcmail.set_busy(true, 'loading');
        form.submit();
    }, true);
});
