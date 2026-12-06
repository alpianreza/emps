use std::path::Path;

use laravel::console::{Console, clap, command};

use crate::employee::masterlist_import;

/// Sync EPMS employees, contracts, and administrative documents from a Masterlist Excel file.
#[derive(clap::Parser)]
#[command(name = "epms:import-masterlist")]
pub(crate) struct ImportMasterlistCommand {
    /// Path to Masterlist Excel (.xls / .xlsx)
    path: String,
    /// Only import active employees and skip exited rows
    #[arg(long)]
    active_only: bool,
}

#[command]
impl ImportMasterlistCommand {
    async fn handle(self, console: &mut Console) -> laravel::Result<()> {
        let filename = Path::new(&self.path)
            .file_name()
            .and_then(|s| s.to_str())
            .unwrap_or("masterlist.xls");
        let report =
            masterlist_import::import_from_path(&self.path, filename, !self.active_only, None, None).await?;
        console.info(format!(
            "Masterlist synced: total_read={}, created={}, updated={}, skipped={}, active={}, exited={}, depts_created={}, pos_created={}",
            report.total_read,
            report.created,
            report.updated,
            report.skipped,
            report.active_imported,
            report.exited_imported,
            report.sections_created,
            report.positions_created
        ));
        Ok(())
    }
}
