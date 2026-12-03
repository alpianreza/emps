mod app;
pub mod audit;
pub mod config;
mod console;
pub mod employee;
pub mod events;
pub mod governance;
pub mod hrd;
pub mod http;
pub mod kpi;
pub mod listeners;
pub mod models;
pub mod operations;
pub mod organization;
pub mod routes;
pub mod scoring;
#[path = "../database/seeders/mod.rs"]
pub mod seeders;
pub mod storage_compat;
pub mod testing;

pub use app::{configure, create};
