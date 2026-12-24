using Microsoft.Win32;

/// <summary>
/// Whether it starts with Windows, for this person only. The person also sees
/// it in the settings of Windows, where they can switch it off.
/// </summary>
class Startup
{
    public const string QuietArgument = "--background";

    const string Run = @"Software\Microsoft\Windows\CurrentVersion\Run";
    const string Approved = @"Software\Microsoft\Windows\CurrentVersion\Explorer\StartupApproved\Run";

    readonly string name;
    readonly string command;

    public Startup(string name, string program)
    {
        this.name = name;
        command = "\"" + program + "\" " + QuietArgument;
    }

    public bool IsOn
    {
        get
        {
            using (RegistryKey run = Registry.CurrentUser.OpenSubKey(Run))
            using (RegistryKey approved = Registry.CurrentUser.OpenSubKey(Approved))
            {
                byte[] choice = approved == null ? null : approved.GetValue(name) as byte[];
                // Windows writes an odd number when the person switches it off there.
                bool isRefused = choice != null && choice.Length > 0 && choice[0] % 2 == 1;

                return run != null && (run.GetValue(name) as string) == command && !isRefused;
            }
        }
        set
        {
            using (RegistryKey run = Registry.CurrentUser.CreateSubKey(Run))
            using (RegistryKey approved = Registry.CurrentUser.OpenSubKey(Approved, true))
            {
                if (value)
                {
                    run.SetValue(name, command);
                }
                else
                {
                    run.DeleteValue(name, false);
                }

                if (approved != null)
                {
                    approved.DeleteValue(name, false);
                }
            }
        }
    }
}
