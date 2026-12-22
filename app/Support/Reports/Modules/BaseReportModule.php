<?php

namespace App\Support\Reports\Modules;

use App\Models\Agreement;
use App\Support\Reports\Contracts\ReportModule;
use Illuminate\Database\Eloquent\Model;

abstract class BaseReportModule implements ReportModule
{
    use InterpretsReportConfig;

    abstract protected function viewName(): string;

    public function allowsMultiple(): bool
    {
        return false;
    }

    public function orientation(): string
    {
        return 'portrait';
    }

    public function sharesPageByDefault(): bool
    {
        return false;
    }

    public function supports(Model $reportable): bool
    {
        return $reportable instanceof Agreement;
    }

    final public function printView(): string
    {
        return 'reports.modules.print.'.$this->viewName();
    }

    final public function editorView(): string
    {
        return 'reports.modules.editor.'.$this->viewName();
    }
}
