; The installer of the helper, for Inno Setup 6. Built by build.ts, which
; writes values.iss with the names, versions, texts and files used here.

[Setup]
AppId={#Id}
AppName={#Name}
AppVersion={#Version}
AppVerName={#Name} {#Version}
VersionInfoVersion={#Version}
UninstallDisplayName={#Name}
UninstallDisplayIcon={app}\{#Id}.exe
; For the current person only, so without an administrator.
PrivilegesRequired=lowest
DefaultDirName={localappdata}\Programs\{#Id}
DisableDirPage=yes
DisableProgramGroupPage=yes
DisableReadyPage=yes
ShowLanguageDialog=no
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
MinVersion=10.0.17763
Compression=lzma2/max
SolidCompression=yes
WizardStyle=modern
SetupIconFile={#IconFile}
; The code below closes the helper, which first gives its task back.
CloseApplications=no
OutputBaseFilename={#Id}-{#Version}-setup

[Languages]
Name: "pt"; MessagesFile: "compiler:Languages\Portuguese.isl"

[Messages]
pt.ConfirmUninstall={#ConfirmUninstall}

[InstallDelete]
; What an earlier version had and this one does not.
Type: filesandordirs; Name: "{app}\helper"
Type: filesandordirs; Name: "{app}\contracts"

[Files]
#include FilesList

[Icons]
Name: "{userprograms}\{#Name}"; Filename: "{app}\{#Id}.exe"

[Run]
Filename: "{app}\{#Id}.exe"; Description: "{#OpenText}"; Flags: nowait postinstall skipifsilent

[Code]
const
  RunKey = 'Software\Microsoft\Windows\CurrentVersion\Run';
  ApprovedKey = 'Software\Microsoft\Windows\CurrentVersion\Explorer\StartupApproved\Run';

{ True once no copy is open. }
function QuitHelper(): Boolean;
var
  Code: Integer;
begin
  Result := not FileExists(ExpandConstant('{app}\{#Id}.exe'))
    or (Exec(ExpandConstant('{app}\{#Id}.exe'), '--quit', '', SW_HIDE, ewWaitUntilTerminated, Code) and (Code = 0));
end;

function RemoveData(): Boolean;
var
  Code: Integer;
begin
  Result := Exec(ExpandConstant('{app}\node\node.exe'),
    ExpandConstant('"{app}\helper\src\main.ts" remove-data --yes'),
    ExpandConstant('{app}'), SW_HIDE, ewWaitUntilTerminated, Code) and (Code = 0);
end;

function PrepareToInstall(var NeedsRestart: Boolean): String;
begin
  if not QuitHelper() then
    Result := '{#QuitFailed}';
end;

{ Runs after the person said yes and before any file is deleted. }
procedure CurUninstallStepChanged(CurUninstallStep: TUninstallStep);
begin
  if CurUninstallStep <> usUninstall then
    exit;

  while not QuitHelper() do
    if SuppressibleMsgBox('{#QuitFailed}', mbError, MB_RETRYCANCEL, IDCANCEL) <> IDRETRY then
      Abort;

  while not RemoveData() do
    if SuppressibleMsgBox('{#RemoveFailed}', mbError, MB_RETRYCANCEL, IDCANCEL) <> IDRETRY then
      break;

  RegDeleteValue(HKEY_CURRENT_USER, RunKey, '{#Id}');
  RegDeleteValue(HKEY_CURRENT_USER, ApprovedKey, '{#Id}');
end;
