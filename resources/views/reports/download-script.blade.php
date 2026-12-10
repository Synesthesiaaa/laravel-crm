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
            const snapshot = this.exportSnapshot;
            this.downloadingReport = true;
            try {
                const blob = await window.crmCaptureReport(this.$refs.reportPage, format);
                if (!this.reportIsCurrent || this.exportSnapshot !== snapshot) return;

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
