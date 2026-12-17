//! Desktop shell: the web front end of the Laravel application runs unchanged in the system
//! web view; its API calls are answered by `bank` (Rust + SQLite) instead of a PHP server.

pub mod bank;

use std::sync::Mutex;

use serde_json::Value;
use tauri::path::BaseDirectory;
use tauri::{AppHandle, Manager, State};
use tauri_plugin_dialog::DialogExt;

use bank::Bank;

struct AppState(Mutex<Bank>);

/// The same API as the web application's `/api/...` routes.
#[tauri::command]
fn api(state: State<'_, AppState>, path: String, body: Option<Value>) -> Result<Value, String> {
    let bank = state.0.lock().map_err(|_| "The question bank is unavailable.".to_string())?;
    bank.handle(&path, body.as_ref()).map_err(|e| format!("Error {} on {}: {}", e.status, path, e.message))
}

/// Export (progress backup, reported questions): ask where to save, then write the file.
/// Returns the chosen path, or null when the dialog was cancelled.
#[tauri::command]
async fn save_text_file(app: AppHandle, filename: String, contents: String) -> Result<Option<String>, String> {
    let Some(target) = app.dialog().file().set_file_name(&filename).blocking_save_file() else {
        return Ok(None);
    };
    let path = target.into_path().map_err(|e| e.to_string())?;
    std::fs::write(&path, contents).map_err(|e| e.to_string())?;
    Ok(Some(path.to_string_lossy().into_owned()))
}

pub fn run() {
    tauri::Builder::default()
        .plugin(tauri_plugin_dialog::init())
        .setup(|app| {
            let db = app.path().resolve("resources/bank.sqlite", BaseDirectory::Resource)?;
            let bank = Bank::open(&db).map_err(|e| format!("Cannot open the question bank at {}: {e}", db.display()))?;
            app.manage(AppState(Mutex::new(bank)));
            Ok(())
        })
        .invoke_handler(tauri::generate_handler![api, save_text_file])
        .run(tauri::generate_context!())
        .expect("error while running the application");
}
