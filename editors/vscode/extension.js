const vscode = require('vscode');
const { LanguageClient, TransportKind } = require('vscode-languageclient/node');

/** @type {LanguageClient | undefined} */
let client;

function activate(context) {
  const config = vscode.workspace.getConfiguration('laravelLsp');
  const php = config.get('phpPath', 'php');
  const server = config.get('serverPath');
  if (!server) {
    vscode.window.showErrorMessage('Laravel LSP: set laravelLsp.serverPath first.');
    return;
  }

  const serverOptions = {
    command: php,
    args: [server],
    transport: TransportKind.stdio,
  };
  const clientOptions = {
    documentSelector: [{ scheme: 'file', language: 'php' }],
  };

  client = new LanguageClient('laravel-lsp', 'Laravel LSP', serverOptions, clientOptions);
  context.subscriptions.push(client.start());
}

function deactivate() {
  return client ? client.stop() : undefined;
}

module.exports = { activate, deactivate };
