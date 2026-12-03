        get canDownloadReport() {
            return this.mode !== 'live' && this.reportIsCurrent && this.exportSnapshot !== null
                && !this.loading && !this.downloadingReport && this.dashboard.availability.status !== 'stale';
        },

        get leadReportSourceMessage() {
            const messages = {
                no_mapped_server: 'No VICIdial server and campaign mapping is available for this selection.',
                database_not_configured: 'The mapped VICIdial server is missing database connection settings.',
                database_access_denied: 'The VICIdial database rejected the reporting credentials or a required read.',
                database_schema_unavailable: 'The VICIdial database is missing a table or column needed for this report.',
                database_connection_failed: 'The CRM could not connect to the mapped VICIdial database. Check the private network route and database connection settings.',
                database_read_failed: 'The VICIdial database could not supply all report data. Check the CRM log for the failed read.',
                incomplete_lifetime_history: 'VICIdial call history does not cover all loaded leads. Affected touched and untouched counts are unavailable.',
            };
            return messages[this.leadReport.source_issue] || 'The VICIdial report source is unavailable.';
        },

        reportCount(value) {
            return value == null ? 'Unavailable' : this.formatNumber(value);
        },

        outcomeRate(value, denominator) {
            return denominator === 0 ? '—' : (value == null ? 'Unavailable' : this.formatPercent(value, 2));
        },

        async downloadReport(format) {
            if (!this.canDownloadReport) return;
            this.downloadingReport = true;
            try {
                const report = JSON.parse(this.exportSnapshot.snapshot);
                const blob = format === 'pdf'
                    ? await window.crmReportPdf(report)
                    : await this.reportInfographic(report);
                const url = URL.createObjectURL(blob);
                const link = document.createElement('a');
                link.href = url;
                link.download = 'vicidial-report.' + format;
                document.body.appendChild(link);
                link.click();
                link.remove();
                setTimeout(() => URL.revokeObjectURL(url), 1000);
            } catch {
                Alpine.store('toast').error('The report download failed. Refresh and try again.');
            } finally {
                this.downloadingReport = false;
            }
        },

        reportInfographic(report) {
            const canvas = document.createElement('canvas');
            canvas.width = 1200;
            canvas.height = 896;
            const context = canvas.getContext('2d');
            const outcomes = report.leads;
            const summary = report.summary;
            const inventory = outcomes.inventory;
            const currentMetrics = report.metric_version === 2;
            const text = (value, x, y, font, color, width = 1096) => {
                context.font = font;
                context.fillStyle = color;
                context.fillText(value, x, y, width);
            };
            const rect = (x, y, width, height, color) => {
                context.fillStyle = color;
                context.fillRect(x, y, width, height);
            };
            const ink = '#152638';
            const muted = '#42566c';
            const touchedColor = '#16766a';
            const untouchedColor = '#4a62ad';
            rect(0, 0, 1200, 896, '#f0f4f8');
            rect(0, 0, 1200, 222, '#153049');
            text('VICIdial Reports', 52, 69, 'bold 47px system-ui', '#ffffff');
            text(report.campaign + ' · ' + report.mapped_campaigns.replaceAll('|', ', '), 52, 113, '25px system-ui', '#ffffff');
            text('Call period ' + report.start + ' to ' + report.end + ' · ' + report.timezone, 52, 150, '22px system-ui', '#d8e4ef');
            text('Dispositions: ' + this.dispositionScopeLabel(report.disposition_scope)
                + (report.ingroups ? ' · In-groups: ' + report.ingroups : '')
                + (report.provisional ? ' · Provisional period' : ''), 52, 185, '19px system-ui', '#d8e4ef');

            const metrics = [
                ['Total Leads', this.reportCount(inventory?.total)],
                ['Touched Leads', this.reportCount(inventory?.touched)],
                ['Untouched Leads', this.reportCount(inventory?.untouched)],
                [currentMetrics ? 'Active Lists' : 'Active Leads', this.reportCount(currentMetrics ? inventory?.active_lists : inventory?.active)],
                ['Contact Rate', currentMetrics
                    ? this.outcomeRate(summary.contact_rate, summary.total_calls)
                    : this.outcomeRate(outcomes.contact_rate, inventory?.touched)],
                ['Abandoned Rate', currentMetrics
                    ? this.outcomeRate(summary.abandoned_rate, summary.total_calls)
                    : this.outcomeRate(outcomes.abandoned_rate, outcomes.human_answered_calls)],
                ['Sales Dispositions', this.reportCount(outcomes.sales_calls)],
            ];
            metrics.forEach(([label, value], index) => {
                const x = 52 + (index % 4) * 278;
                const y = 252 + Math.floor(index / 4) * 146;
                rect(x, y, 262, 128, '#ffffff');
                text(label, x + 20, y + 40, '22px system-ui', muted, 222);
                text(value, x + 20, y + 93, 'bold 39px system-ui', ink, 222);
            });

            text(currentMetrics ? 'Lifetime lead coverage' : 'Lead coverage since each list’s last reset', 52, 582, 'bold 27px system-ui', ink);
            const coverageAvailable = inventory?.touched != null && inventory?.untouched != null;
            const total = coverageAvailable ? inventory.touched + inventory.untouched : 0;
            if (total > 0) {
                const touchedWidth = 1096 * inventory.touched / total;
                rect(52, 604, touchedWidth, 38, touchedColor);
                rect(52 + touchedWidth, 604, 1096 - touchedWidth, 38, untouchedColor);
                text('Touched  ' + this.formatNumber(inventory.touched), 52, 678, 'bold 22px system-ui', touchedColor);
                text('Untouched  ' + this.formatNumber(inventory.untouched), 600, 678, 'bold 22px system-ui', untouchedColor);
            } else if (!inventory) {
                text('Lead inventory unavailable', 52, 634, '23px system-ui', muted);
            } else {
                text(coverageAvailable ? 'No leads in the listed campaigns' : 'Lifetime lead coverage unavailable', 52, 634, '23px system-ui', muted);
            }
            text(currentMetrics
                ? 'Contact Rate = answered calls / all calls. Abandoned Rate = Agent Not Available / all calls.'
                : 'Contact rate uses unique agent-connected leads. Abandoned rate uses human-answered outbound calls.', 52, 739, '19px system-ui', muted);
            if (inventory) {
                const scope = currentMetrics ? 'All mapped campaigns · ' : '';
                text(scope + 'Inventory as of ' + inventory.as_of, 52, 778, '18px system-ui', muted);
            }
            text(report.observed_at ? 'Call report fetched ' + report.observed_at : 'Call report fetch time unavailable',
                52, 812, '18px system-ui', muted);
            if (report.reconciliation !== 'approved') {
                text('Native VICIdial reconciliation pending', 52, 850, 'bold 18px system-ui', muted);
            }

            return new Promise((resolve, reject) => {
                canvas.toBlob(blob => blob ? resolve(blob) : reject(new Error('JPEG encoding failed')), 'image/jpeg', 0.92);
            });
        },
